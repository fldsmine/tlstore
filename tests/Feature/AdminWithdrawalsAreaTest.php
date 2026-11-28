<?php

namespace Tests\Feature;

use App\Application\Actions\Moderation\SettleWithdrawal;
use App\Application\Actions\Wallets\RequestWithdrawal;
use App\Enums\WalletType;
use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\Country;
use App\Models\LedgerEntry;
use App\Models\Notification;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WithdrawalOption;
use App\Models\WithdrawalRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Admin console → Withdrawals: the dedicated queue that replaced the generic
 * `/admin/modules/withdrawal-moderation` CRUD screen, its JSON endpoints and
 * the settlement hand-off to SettleWithdrawal.
 */
class AdminWithdrawalsAreaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // users.country_code is a foreign key to countries.code.
        Country::query()->firstOrCreate(['code' => 'NG'], [
            'name' => 'Nigeria',
            'default_currency' => 'NGN',
            'is_available' => true,
        ]);
    }

    public function test_the_generic_module_is_gone_and_the_old_url_redirects(): void
    {
        $this->assertNull(config('admin.modules.withdrawal-moderation'));

        $this->actingAs($this->admin('super_admin'), 'admin')
            ->get('/admin/modules/withdrawal-moderation')
            ->assertRedirect(route('admin.withdrawals.index'));

        $this->actingAs($this->admin('finance'), 'admin')
            ->get('/admin/modules/withdrawal-moderation')
            ->assertRedirect(route('admin.withdrawals.index'));
    }

    public function test_the_area_requires_an_admin_session(): void
    {
        $withdrawal = $this->requestWithdrawal($this->user());

        $this->get(route('admin.withdrawals.index'))->assertRedirect(route('admin.login'));
        $this->getJson(route('admin.withdrawals.data'))->assertRedirect(route('admin.login'));
        $this->getJson(route('admin.withdrawals.show', $withdrawal->id))->assertRedirect(route('admin.login'));
        $this->postJson(route('admin.withdrawals.settle', $withdrawal->id), [])->assertRedirect(route('admin.login'));
    }

    public function test_finance_roles_may_open_it_and_others_may_not(): void
    {
        foreach (['super_admin', 'admin', 'finance'] as $role) {
            $this->actingAs($this->admin($role), 'admin')
                ->get(route('admin.withdrawals.index'))
                ->assertOk()
                ->assertSee('window.TL_WITHDRAWALS', false)
                ->assertSee('js/admin/withdrawals.js', false);
        }

        foreach (['content_admin', 'moderator'] as $role) {
            $this->actingAs($this->admin($role), 'admin')
                ->get(route('admin.withdrawals.index'))
                ->assertForbidden();

            $this->actingAs($this->admin($role), 'admin')
                ->getJson(route('admin.withdrawals.data'))
                ->assertForbidden();
        }
    }

    public function test_the_queue_lists_pending_requests_with_fee_math_and_filters(): void
    {
        $user = $this->user();
        [$wallet, $option] = $this->walletAndOption($user);

        $pending = $this->requestWithdrawal($user, wallet: $wallet, option: $option);
        $settled = $this->requestWithdrawal($user, wallet: $wallet, option: $option);
        app(SettleWithdrawal::class)->handle($this->admin('super_admin'), $settled, 'paid', 'REF-1', null);

        $admin = $this->admin('finance');

        $response = $this->actingAs($admin, 'admin')
            ->getJson(route('admin.withdrawals.data'))
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('rows.0.id', $pending->id)
            ->assertJsonPath('rows.0.status', 'pending')
            ->assertJsonPath('rows.0.can_settle', true)
            ->assertJsonPath('rows.0.user.name', 'Withdrawal Tester')
            ->assertJsonPath('filters.status', 'pending')
            ->assertJsonStructure([
                'rows' => [['id', 'user' => ['name', 'username', 'email', 'href'], 'amount', 'fee', 'payout', 'currency', 'method', 'wallet', 'status_label', 'status_tone', 'requested_at', 'can_settle']],
                'meta' => ['current_page', 'last_page', 'per_page', 'total', 'from', 'to'],
                'stats' => [['label', 'value', 'hint']],
                'status_counts' => ['all', 'pending', 'paid', 'rejected'],
            ]);

        // NGN 500.00 requested, 10% fee → NGN 50.00 fee, NGN 450.00 payout.
        $this->assertSame('500.00', $response->json('rows.0.amount'));
        $this->assertSame('50.00', $response->json('rows.0.fee'));
        $this->assertSame('450.00', $response->json('rows.0.payout'));
        $this->assertSame('NGN', $response->json('rows.0.currency'));
        $this->assertSame(1, $response->json('status_counts.pending'));
        $this->assertSame(1, $response->json('status_counts.paid'));
        $this->assertSame(2, $response->json('status_counts.all'));

        $this->actingAs($admin, 'admin')
            ->getJson(route('admin.withdrawals.data').'?status=all')
            ->assertOk()
            ->assertJsonPath('meta.total', 2);

        $this->actingAs($admin, 'admin')
            ->getJson(route('admin.withdrawals.data').'?status=paid')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('rows.0.id', $settled->id);

        $this->actingAs($admin, 'admin')
            ->getJson(route('admin.withdrawals.data').'?q=withdrawal-tester')
            ->assertOk()
            ->assertJsonPath('meta.total', 1);

        $this->actingAs($admin, 'admin')
            ->getJson(route('admin.withdrawals.data').'?q=nobody&status=all')
            ->assertOk()
            ->assertJsonPath('meta.total', 0);

        // Unknown filter values fall back to the defaults instead of leaking through.
        $this->actingAs($admin, 'admin')
            ->getJson(route('admin.withdrawals.data').'?status=hacked&sort=bogus&from=not-a-date')
            ->assertOk()
            ->assertJsonPath('filters.status', 'pending')
            ->assertJsonPath('filters.sort', 'newest')
            ->assertJsonPath('filters.from', '');
    }

    public function test_marking_paid_settles_the_request_and_notifies_the_user(): void
    {
        $user = $this->user();
        $withdrawal = $this->requestWithdrawal($user);

        $this->actingAs($this->admin('finance'), 'admin')
            ->postJson(route('admin.withdrawals.settle', $withdrawal->id), [
                'decision' => 'paid',
                'provider_reference' => 'BANK-REF-778812',
                'confirm' => true,
            ])
            ->assertOk()
            ->assertJsonPath('row.status', 'paid')
            ->assertJsonPath('row.can_settle', false)
            ->assertJsonPath('row.provider_reference', 'BANK-REF-778812');

        $withdrawal->refresh();
        $this->assertSame('paid', $withdrawal->status->value);
        $this->assertSame('BANK-REF-778812', $withdrawal->provider_reference);
        $this->assertNotNull($withdrawal->processed_at);

        $reservation = LedgerEntry::query()->where('source_type', 'withdrawal_request')->where('source_id', $withdrawal->id)
            ->where('entry_type', 'withdrawal_reservation')->firstOrFail();
        $this->assertSame('posted', $reservation->status->value);
        $this->assertSame(0, LedgerEntry::query()->where('idempotency_key', 'withdrawal-release:'.$withdrawal->id)->count());
        $this->assertDatabaseHas('notifications', ['notification_key' => 'withdrawal-decision-'.$withdrawal->id]);
        $this->assertSame(1, AuditLog::query()->where('action', 'withdrawal.paid')->where('entity_id', (string) $withdrawal->id)->count());

        // A settled request cannot be settled twice.
        $this->actingAs($this->admin('finance'), 'admin')
            ->postJson(route('admin.withdrawals.settle', $withdrawal->id), [
                'decision' => 'paid',
                'confirm' => true,
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'This withdrawal is no longer pending.');
    }

    public function test_rejecting_releases_the_reserved_funds_and_sends_the_reason(): void
    {
        $user = $this->user();
        $withdrawal = $this->requestWithdrawal($user);

        $this->actingAs($this->admin('super_admin'), 'admin')
            ->postJson(route('admin.withdrawals.settle', $withdrawal->id), [
                'decision' => 'rejected',
                'reason' => 'Bank details could not be verified.',
                'confirm' => true,
            ])
            ->assertOk()
            ->assertJsonPath('row.status', 'rejected')
            ->assertJsonPath('row.status_label', 'Rejected');

        $withdrawal->refresh();
        $this->assertSame('rejected', $withdrawal->status->value);
        $this->assertSame('Bank details could not be verified.', $withdrawal->failure_reason);

        $release = LedgerEntry::query()->where('idempotency_key', 'withdrawal-release:'.$withdrawal->id)->firstOrFail();
        $this->assertSame('withdrawal_release', $release->entry_type);
        $this->assertSame(50000, (int) $release->amount_minor);
        $this->assertSame('credit', $release->direction->value);
        $this->assertSame('posted', $release->status->value);

        $notification = Notification::query()->where('notification_key', 'withdrawal-decision-'.$withdrawal->id)->firstOrFail();
        $this->assertStringContainsString('Bank details could not be verified.', (string) $notification->body);
        $this->assertSame(1, AuditLog::query()->where('action', 'withdrawal.rejected')->where('entity_id', (string) $withdrawal->id)->count());
    }

    public function test_settlement_requires_confirmation_a_valid_decision_and_a_reason_to_reject(): void
    {
        $withdrawal = $this->requestWithdrawal($this->user());
        $admin = $this->admin('finance');

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.withdrawals.settle', $withdrawal->id), ['decision' => 'paid'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['confirm']);

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.withdrawals.settle', $withdrawal->id), ['decision' => 'approved', 'confirm' => true])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['decision']);

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.withdrawals.settle', $withdrawal->id), ['decision' => 'rejected', 'confirm' => true])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['reason']);

        $this->assertSame('pending', $withdrawal->refresh()->status->value);

        $this->actingAs($admin, 'admin')
            ->getJson(route('admin.withdrawals.show', 999999))
            ->assertNotFound();
    }

    public function test_the_request_drawer_returns_payout_details_ledger_and_context(): void
    {
        $user = $this->user();
        $withdrawal = $this->requestWithdrawal($user);

        $response = $this->actingAs($this->admin('finance'), 'admin')
            ->getJson(route('admin.withdrawals.show', $withdrawal->id))
            ->assertOk()
            ->assertJsonPath('request.id', $withdrawal->id)
            ->assertJsonPath('request.can_settle', true)
            ->assertJsonPath('context.user_withdrawals', 1)
            ->assertJsonPath('context.user_pending', 1)
            ->assertJsonStructure([
                'request' => ['id', 'status', 'payout_details' => [['label', 'value']], 'wallet', 'method'],
                'ledger' => [['label', 'amount', 'status', 'direction']],
                'activity',
                'context' => ['user_withdrawals', 'user_pending', 'wallet_balance'],
            ]);

        $labels = collect($response->json('request.payout_details'))->pluck('value', 'label')->all();
        $this->assertSame('0123456789', $labels['Account number']);
        $this->assertSame('GTBank', $labels['Bank']);

        $this->assertSame('Withdrawal Reservation', $response->json('ledger.0.label'));
        $this->assertSame('reserved', $response->json('ledger.0.status'));
        $this->assertSame('500.00', $response->json('ledger.0.amount'));
        $this->assertSame([], $response->json('activity'));

        // After settling, the drawer reflects the decision and the audit trail.
        app(SettleWithdrawal::class)->handle($this->admin('super_admin'), $withdrawal, 'paid', 'REF-9', null);

        $this->actingAs($this->admin('finance'), 'admin')
            ->getJson(route('admin.withdrawals.show', $withdrawal->id))
            ->assertOk()
            ->assertJsonPath('request.can_settle', false)
            ->assertJsonPath('request.failure_reason', '')
            ->assertJsonPath('activity.0.action', 'withdrawal.paid');
    }

    public function test_the_dashboard_points_withdrawals_at_the_new_workspace(): void
    {
        $this->requestWithdrawal($this->user());

        $this->actingAs($this->admin('super_admin'), 'admin')
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee(route('admin.withdrawals.index'), false)
            ->assertDontSee('/admin/modules/withdrawal-moderation', false);
    }

    // -----------------------------------------------------------------------
    // Fixtures
    // -----------------------------------------------------------------------

    private function admin(string $role): Admin
    {
        return Admin::query()->create([
            'full_name' => ucfirst($role).' Admin',
            'email' => $role.'-'.Str::lower(Str::random(6)).'@tlstore.test',
            'password' => 'StrongPassword!2345',
            'role' => $role,
            'status' => 'active',
        ]);
    }

    private function user(): User
    {
        static $counter = 0;
        $counter++;

        return User::query()->create([
            'full_name' => 'Withdrawal Tester',
            'username' => 'withdrawal-tester-'.$counter,
            'email' => 'withdrawal-tester-'.$counter.'@example.test',
            'country_code' => 'NG',
            'preferred_currency' => 'NGN',
            'wallet_currency' => 'NGN',
            'role' => 'reviewer',
            'status' => 'active',
        ]);
    }

    /**
     * @return array{0: Wallet, 1: WithdrawalOption}
     */
    private function walletAndOption(User $user): array
    {
        $wallet = Wallet::query()->create([
            'user_id' => $user->id,
            'wallet_type' => WalletType::Referral,
            'currency' => 'NGN',
            'status' => 'active',
        ]);
        $wallet->forceFill(['balance_minor' => 1000000])->save();

        $option = WithdrawalOption::query()->create([
            'option_id' => 'bank-transfer-'.Str::lower(Str::random(6)),
            'name' => 'Bank transfer',
            'fields' => ['account_number', 'bank_name'],
            'currency' => 'NGN',
            'tax' => 10,
            'min_withdrawal' => 0,
            'is_available' => true,
            'order' => 0,
        ]);

        return [$wallet, $option];
    }

    private function requestWithdrawal(User $user, ?Wallet $wallet = null, ?WithdrawalOption $option = null): WithdrawalRequest
    {
        [$defaultWallet, $defaultOption] = $wallet && $option ? [null, null] : $this->walletAndOption($user);

        return app(RequestWithdrawal::class)->handle(
            $user,
            ($wallet ?? $defaultWallet)->id,
            ($option ?? $defaultOption)->id,
            50000,
            ['account_number' => '0123456789', 'bank_name' => 'GTBank'],
            'wd-'.Str::uuid(),
        );
    }
}
