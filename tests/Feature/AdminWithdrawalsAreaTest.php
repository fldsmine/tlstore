<?php

namespace Tests\Feature;

use App\Application\Actions\Moderation\MarkWithdrawalsProcessing;
use App\Application\Actions\Moderation\SettleWithdrawal;
use App\Application\Actions\Wallets\RequestWithdrawal;
use App\Application\Withdrawals\PayoutInstruction;
use App\Enums\WalletType;
use App\Models\Admin;
use App\Models\Bank;
use App\Models\AuditLog;
use App\Models\Country;
use App\Models\LedgerEntry;
use App\Models\Notification;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WithdrawalOption;
use App\Models\WithdrawalRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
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
            ->assertJsonPath('message', 'This withdrawal is no longer open for settlement.');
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
    // Batch processing, rejection and the Excel payout sheet
    // -----------------------------------------------------------------------

    public function test_bulk_processing_claims_open_requests_and_explains_the_skips(): void
    {
        $user = $this->user();
        [$wallet, $option] = $this->walletAndOption($user);

        $first = $this->requestWithdrawal($user, $wallet, $option);
        $second = $this->requestWithdrawal($user, $wallet, $option);
        $settled = $this->requestWithdrawal($user, $wallet, $option);
        app(SettleWithdrawal::class)->handle($this->admin('super_admin'), $settled, 'paid', 'REF-2', null);

        $this->actingAs($this->admin('finance'), 'admin')
            ->postJson(route('admin.withdrawals.bulk.processing'), ['ids' => [$first->id, $second->id, $settled->id]])
            ->assertOk()
            ->assertJsonPath('updated.0', $first->id)
            ->assertJsonPath('updated.1', $second->id)
            ->assertJsonPath('skipped.0.id', $settled->id)
            ->assertJsonPath('rows.0.status', 'processing')
            ->assertJsonPath('rows.0.can_settle', true)
            ->assertJsonPath('rows.0.can_process', false)
            ->assertJsonPath('status_counts.processing', 2);

        $this->assertSame('processing', $first->refresh()->status->value);
        $this->assertSame('processing', $second->refresh()->status->value);
        $this->assertSame('paid', $settled->refresh()->status->value);

        // Processing is not settlement: the reservation is untouched and the
        // member has nothing to be told yet.
        $reservation = LedgerEntry::query()->where('source_type', 'withdrawal_request')
            ->where('source_id', $first->id)->where('entry_type', 'withdrawal_reservation')->firstOrFail();
        $this->assertSame('reserved', $reservation->status->value);
        $this->assertSame(0, Notification::query()->where('notification_key', 'withdrawal-decision-'.$first->id)->count());

        $this->assertSame(2, AuditLog::query()->where('action', 'withdrawal.processing')->count());
    }

    public function test_batch_endpoints_require_a_selection(): void
    {
        $admin = $this->admin('finance');

        foreach ([
            route('admin.withdrawals.bulk.processing'),
            route('admin.withdrawals.bulk.reject'),
            route('admin.withdrawals.bulk.paid'),
            route('admin.withdrawals.bulk.download'),
            route('admin.withdrawals.auto_pay.all'),
        ] as $url) {
            $this->actingAs($admin, 'admin')
                ->postJson($url, [])
                ->assertStatus(422)
                ->assertJsonValidationErrors(['ids']);
        }
    }

    public function test_bulk_reject_releases_every_selected_wallet_with_one_reason(): void
    {
        $user = $this->user();
        [$wallet, $option] = $this->walletAndOption($user);

        $first = $this->requestWithdrawal($user, $wallet, $option);
        $second = $this->requestWithdrawal($user, $wallet, $option);

        $this->actingAs($this->admin('super_admin'), 'admin')
            ->postJson(route('admin.withdrawals.bulk.reject'), [
                'ids' => [$first->id, $second->id],
                'reason' => 'Bank details could not be verified.',
            ])
            ->assertOk()
            ->assertJsonPath('updated.0', $first->id)
            ->assertJsonPath('updated.1', $second->id)
            ->assertJsonPath('rows.0.status', 'rejected');

        foreach ([$first, $second] as $withdrawal) {
            $this->assertSame('rejected', $withdrawal->refresh()->status->value);
            $this->assertSame('Bank details could not be verified.', $withdrawal->failure_reason);

            $release = LedgerEntry::query()->where('idempotency_key', 'withdrawal-release:'.$withdrawal->id)->firstOrFail();
            $this->assertSame('credit', $release->direction->value);
            $this->assertSame(50000, (int) $release->amount_minor);
            $this->assertSame(1, Notification::query()->where('notification_key', 'withdrawal-decision-'.$withdrawal->id)->count());
        }

        // A rejected request cannot be rejected (or paid) again.
        $this->actingAs($this->admin('super_admin'), 'admin')
            ->postJson(route('admin.withdrawals.bulk.reject'), [
                'ids' => [$first->id],
                'reason' => 'Second attempt.',
            ])
            ->assertOk()
            ->assertJsonPath('updated', [])
            ->assertJsonPath('skipped.0.reason', 'Only an open request can be rejected.');
    }

    public function test_bulk_mark_paid_settles_the_selection_and_skips_closed_requests(): void
    {
        $user = $this->user();
        [$wallet, $option] = $this->walletAndOption($user);

        $first = $this->requestWithdrawal($user, $wallet, $option);
        $second = $this->requestWithdrawal($user, $wallet, $option);
        $closed = $this->requestWithdrawal($user, $wallet, $option);
        app(SettleWithdrawal::class)->handle($this->admin('super_admin'), $closed, 'rejected', null, 'Already refused.');

        $this->actingAs($this->admin('finance'), 'admin')
            ->postJson(route('admin.withdrawals.bulk.paid'), [
                'ids' => [$first->id, $second->id, $closed->id],
                'provider_reference' => 'BANK-RUN-2026-11-27',
            ])
            ->assertOk()
            ->assertJsonPath('updated.0', $first->id)
            ->assertJsonPath('updated.1', $second->id)
            ->assertJsonPath('skipped.0.id', $closed->id)
            ->assertJsonPath('rows.0.status', 'paid')
            ->assertJsonPath('rows.0.provider_reference', 'BANK-RUN-2026-11-27');

        foreach ([$first, $second] as $withdrawal) {
            $this->assertSame('paid', $withdrawal->refresh()->status->value);
            $this->assertSame('BANK-RUN-2026-11-27', $withdrawal->provider_reference);

            $reservation = LedgerEntry::query()->where('source_type', 'withdrawal_request')
                ->where('source_id', $withdrawal->id)->where('entry_type', 'withdrawal_reservation')->firstOrFail();
            $this->assertSame('posted', $reservation->status->value);
            $this->assertSame(1, Notification::query()->where('notification_key', 'withdrawal-decision-'.$withdrawal->id)->count());
        }

        $this->assertSame(2, AuditLog::query()->where('action', 'withdrawal.paid')->count());
    }

    public function test_download_and_mark_processing_returns_an_excel_sheet_and_moves_the_requests(): void
    {
        $user = $this->user();
        [$wallet, $option] = $this->walletAndOption($user);

        $first = $this->requestWithdrawal($user, $wallet, $option);
        $second = $this->requestWithdrawal($user, $wallet, $option);

        $response = $this->actingAs($this->admin('finance'), 'admin')
            ->post(route('admin.withdrawals.bulk.download'), [
                'ids' => [$first->id, $second->id],
                'mark' => 'processing',
            ]);

        $response->assertOk();
        $this->assertStringContainsString(
            'spreadsheetml.sheet',
            (string) $response->headers->get('Content-Type'),
        );
        $this->assertStringContainsString('.xlsx', (string) $response->headers->get('Content-Disposition'));
        $this->assertSame('2', $response->headers->get('X-Withdrawal-Rows'));
        $this->assertSame('2', $response->headers->get('X-Withdrawal-Marked'));

        $bytes = (string) $response->getContent();

        // A spreadsheet is a ZIP of XML parts, and the entry names are always
        // plain, whether the entry itself is stored or deflated.
        $this->assertStringStartsWith("PK\x03\x04", $bytes);
        $this->assertStringContainsString('[Content_Types].xml', $bytes);
        $this->assertStringContainsString('xl/worksheets/sheet1.xml', $bytes);

        $sheet = $this->sheetXml($bytes);
        $this->assertStringContainsString('Account number', $sheet);
        $this->assertStringContainsString('0123456789', $sheet);
        $this->assertStringContainsString('GTBank', $sheet);
        $this->assertStringContainsString('450', $sheet);

        $this->assertSame('processing', $first->refresh()->status->value);
        $this->assertSame('processing', $second->refresh()->status->value);
        $this->assertSame(1, AuditLog::query()->where('action', 'withdrawal.exported_and_processing')->count());
    }

    public function test_download_and_mark_paid_settles_processing_requests(): void
    {
        $user = $this->user();
        [$wallet, $option] = $this->walletAndOption($user);

        $first = $this->requestWithdrawal($user, $wallet, $option);
        $second = $this->requestWithdrawal($user, $wallet, $option);

        app(MarkWithdrawalsProcessing::class)->handle($this->admin('super_admin'), [$first->id, $second->id]);

        $this->actingAs($this->admin('finance'), 'admin')
            ->post(route('admin.withdrawals.bulk.download'), [
                'ids' => [$first->id, $second->id],
                'mark' => 'paid',
            ])
            ->assertOk()
            ->assertHeader('X-Withdrawal-Marked', '2');

        foreach ([$first, $second] as $withdrawal) {
            $this->assertSame('paid', $withdrawal->refresh()->status->value);

            $reservation = LedgerEntry::query()->where('source_type', 'withdrawal_request')
                ->where('source_id', $withdrawal->id)->where('entry_type', 'withdrawal_reservation')->firstOrFail();
            $this->assertSame('posted', $reservation->status->value);
            $this->assertSame(1, Notification::query()->where('notification_key', 'withdrawal-decision-'.$withdrawal->id)->count());
        }

        $this->assertSame(1, AuditLog::query()->where('action', 'withdrawal.exported_and_paid')->count());
    }

    public function test_download_refuses_a_selection_that_cannot_be_paid_and_changes_nothing(): void
    {
        $user = $this->user();
        [$wallet, $option] = $this->walletAndOption($user);
        $pending = $this->requestWithdrawal($user, $wallet, $option);

        // Marking paid only applies to requests already in processing.
        $this->actingAs($this->admin('finance'), 'admin')
            ->postJson(route('admin.withdrawals.bulk.download'), [
                'ids' => [$pending->id],
                'mark' => 'paid',
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Nothing in that selection can be paid: Only a processing request can be marked paid from a download.');

        $this->assertSame('pending', $pending->refresh()->status->value);
        $this->assertSame(0, AuditLog::query()->where('action', 'withdrawal.exported_and_paid')->count());
    }

    // -----------------------------------------------------------------------
    // Auto pay through the active provider
    // -----------------------------------------------------------------------

    public function test_auto_pay_pays_a_processing_request_and_records_the_provider_reference(): void
    {
        $this->bachsIsConfigured();

        $user = $this->user();
        [$wallet, $option] = $this->walletAndOption($user);
        $withdrawal = $this->requestWithdrawal($user, $wallet, $option);
        app(MarkWithdrawalsProcessing::class)->handle($this->admin('super_admin'), [$withdrawal->id]);

        Http::fake([
            '*/payouts/estimate' => Http::response(['amount' => '450.00', 'currency' => 'NGN', 'withdrawal_fee' => '10.00', 'gross_from_amount' => '460.00'], 200),
            '*/accounts/*' => Http::response([
                'id' => 'acct_test1',
                'fields' => ['payout_destination' => ['id' => 'pd_test1', 'currency' => 'NGN']],
                'configuration' => ['recipient' => ['capabilities' => ['payouts' => ['status' => 'active']]]],
            ], 200),
            '*/accounts' => Http::response(['id' => 'acct_test1'], 201),
            '*/balances' => Http::response(['balances' => [['currency' => 'NGN', 'available_balance' => '0.00']]], 200),
            '*/transfers' => Http::response(['id' => 'tr_test1', 'amount' => '460.00'], 201),
            '*/payouts' => Http::response(['id' => 'payout_test1', 'status' => 'processing'], 201),
        ]);

        $response = $this->actingAs($this->admin('finance'), 'admin')
            ->postJson(route('admin.withdrawals.auto_pay', $withdrawal->id))
            ->assertOk()
            ->assertJsonPath('result.ok', true)
            ->assertJsonPath('result.status', 'paid')
            ->assertJsonPath('row.status', 'paid')
            ->assertJsonPath('row.provider_reference', 'payout_test1')
            ->assertJsonPath('row.auto.provider', 'bachs')
            ->assertJsonPath('row.auto.status', 'accepted');

        $this->assertStringContainsString('Bachs accepted payout payout_test1', (string) $response->json('message'));

        $withdrawal->refresh();
        $this->assertSame('paid', $withdrawal->status->value);
        $this->assertSame('payout_test1', $withdrawal->provider_reference);
        $this->assertSame('bachs', $withdrawal->auto_provider);
        $this->assertSame('accepted', $withdrawal->auto_pay_status);
        $this->assertSame('payout_test1', $withdrawal->auto_pay_reference);
        $this->assertSame(1, (int) $withdrawal->auto_pay_attempts);
        $this->assertNull($withdrawal->failure_reason);
        $this->assertNotNull($withdrawal->processed_at);

        $reservation = LedgerEntry::query()->where('source_type', 'withdrawal_request')
            ->where('source_id', $withdrawal->id)->where('entry_type', 'withdrawal_reservation')->firstOrFail();
        $this->assertSame('posted', $reservation->status->value);
        $this->assertSame(1, Notification::query()->where('notification_key', 'withdrawal-decision-'.$withdrawal->id)->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'withdrawal.auto_pay_succeeded')->count());

        // The payee is onboarded once and cached for the member's next payout.
        $recipient = \App\Models\WithdrawalPayoutRecipient::query()->where('user_id', $user->id)->firstOrFail();
        $this->assertSame('acct_test1', $recipient->external_account_id);
        $this->assertSame('pd_test1', $recipient->destination_id);
        $this->assertSame('active', $recipient->status);

        // The payout carried the payout amount (not the gross) and the request reference.
        $requestId = (int) $withdrawal->id;
        Http::assertSent(function ($request) use ($requestId) {
            return str_ends_with($request->url(), '/payouts')
                && $request['destination'] === 'pd_test1'
                && $request['amount'] === '450.00'
                && $request['reference'] === 'WD-'.$requestId
                && $request->hasHeader('X-Account-Id', 'acct_test1')
                && $request->hasHeader('Idempotency-Key', 'withdrawal-'.$requestId);
        });
    }

    public function test_auto_pay_keeps_a_refused_payout_in_processing_with_the_provider_reason(): void
    {
        $this->bachsIsConfigured();

        $user = $this->user();
        [$wallet, $option] = $this->walletAndOption($user);
        $withdrawal = $this->requestWithdrawal($user, $wallet, $option);
        app(MarkWithdrawalsProcessing::class)->handle($this->admin('super_admin'), [$withdrawal->id]);

        Http::fake([
            '*/payouts/estimate' => Http::response(['gross_from_amount' => '460.00'], 200),
            '*/accounts/*' => Http::response([
                'fields' => ['payout_destination' => ['id' => 'pd_test1']],
                'configuration' => ['recipient' => ['capabilities' => ['payouts' => ['status' => 'active']]]],
            ], 200),
            '*/accounts' => Http::response(['id' => 'acct_test1'], 201),
            '*/balances' => Http::response(['balances' => [['currency' => 'NGN', 'available_balance' => '0.00']]], 200),
            '*/transfers' => Http::response(['id' => 'tr_test1'], 201),
            '*/payouts' => Http::response(['code' => 'INSUFFICIENT_BALANCE', 'message' => 'The payout account cannot cover this payout.'], 400),
        ]);

        $this->actingAs($this->admin('finance'), 'admin')
            ->postJson(route('admin.withdrawals.auto_pay', $withdrawal->id))
            ->assertOk()
            ->assertJsonPath('result.ok', false)
            ->assertJsonPath('result.status', 'failed')
            ->assertJsonPath('row.status', 'processing')
            ->assertJsonPath('row.can_auto_pay', true);

        $withdrawal->refresh();
        $this->assertSame('processing', $withdrawal->status->value);
        $this->assertSame('failed', $withdrawal->auto_pay_status);
        $this->assertNull($withdrawal->provider_reference);
        $this->assertNull($withdrawal->processed_at);
        $this->assertStringContainsString('INSUFFICIENT_BALANCE', (string) $withdrawal->failure_reason);
        $this->assertSame(1, (int) $withdrawal->auto_pay_attempts);

        // Nothing moved: the reservation is still held and nobody was told.
        $reservation = LedgerEntry::query()->where('source_type', 'withdrawal_request')
            ->where('source_id', $withdrawal->id)->where('entry_type', 'withdrawal_reservation')->firstOrFail();
        $this->assertSame('reserved', $reservation->status->value);
        $this->assertSame(0, Notification::query()->where('notification_key', 'withdrawal-decision-'.$withdrawal->id)->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'withdrawal.auto_pay_failed')->count());
    }

    public function test_bank_names_typed_loosely_resolve_to_the_directory_code(): void
    {
        Bank::query()->create([
            'name' => 'Guaranty Trust Bank Plc',
            'code' => '058',
            'tag' => 'gtbank',
            'country' => 'NG',
            'is_active' => true,
        ]);

        $user = $this->user();
        [$wallet, $option] = $this->walletAndOption($user);
        $withdrawal = $this->requestWithdrawal($user, $wallet, $option);

        // The app's bank field is free text, so the same bank arrives as any of
        // these; each must find the NIP code the provider needs.
        foreach (['Guaranty Trust Bank Plc', 'GTBank', 'GT Bank', 'gtbank plc', 'Guaranty Trust'] as $typed) {
            $withdrawal->forceFill([
                'payout_details' => ['account_number' => '0123456789', 'bank_name' => $typed],
            ])->save();

            $this->assertSame('058', PayoutInstruction::bankCodeFor($withdrawal->refresh()), 'Code for “'.$typed.'”');
            $this->assertSame([], PayoutInstruction::problems($withdrawal->refresh()), 'Problems for “'.$typed.'”');
        }

        // An ambiguous name is not guessed at.
        Bank::query()->create([
            'name' => 'Guaranty Trust Bank (Ghana) Limited',
            'code' => 'GH058',
            'tag' => 'guaranty-trust-ghana',
            'country' => 'GH',
            'is_active' => true,
        ]);

        $withdrawal->forceFill([
            'payout_details' => ['account_number' => '0123456789', 'bank_name' => 'Guaranty Trust'],
        ])->save();

        $this->assertSame('058', PayoutInstruction::bankCodeFor($withdrawal->refresh()));
    }

    public function test_a_processing_request_without_payout_details_says_why_auto_pay_is_blocked(): void
    {
        $this->bachsIsConfigured();

        $user = $this->user();
        [$wallet, $option] = $this->walletAndOption($user);
        $withdrawal = $this->requestWithdrawal($user, $wallet, $option);

        // The shape the demo seeder writes: nothing a bank could be paid with.
        $withdrawal->forceFill([
            'payout_details' => ['demo' => true, 'destination' => 'test-only'],
        ])->save();

        app(MarkWithdrawalsProcessing::class)->handle($this->admin('super_admin'), [$withdrawal->id]);

        $response = $this->actingAs($this->admin('finance'), 'admin')
            ->getJson(route('admin.withdrawals.data').'?status=processing')
            ->assertOk()
            ->assertJsonPath('rows.0.status', 'processing')
            ->assertJsonPath('rows.0.can_auto_pay', false);

        // The reason reaches the console, so the row can say what to fix instead
        // of simply hiding the option.
        $this->assertStringContainsString('no payout account number', (string) $response->json('rows.0.auto_pay_reason'));
    }

    public function test_an_unknown_bank_is_named_in_the_auto_pay_refusal(): void
    {
        $this->bachsIsConfigured();

        $user = $this->user();
        [$wallet, $option] = $this->walletAndOption($user);
        $withdrawal = $this->requestWithdrawal($user, $wallet, $option);
        $withdrawal->forceFill([
            'payout_details' => ['account_number' => '0123456789', 'bank_name' => 'Imaginary Bank'],
        ])->save();

        app(MarkWithdrawalsProcessing::class)->handle($this->admin('super_admin'), [$withdrawal->id]);

        // The reason names the bank and the screen that fixes it, so "auto pay
        // does nothing" never comes back as a silent no-op.
        $reason = (string) $this->actingAs($this->admin('finance'), 'admin')
            ->getJson(route('admin.withdrawals.data').'?status=processing')
            ->assertOk()
            ->assertJsonPath('rows.0.can_auto_pay', false)
            ->json('rows.0.auto_pay_reason');

        $this->assertStringContainsString('Imaginary Bank', $reason);
        $this->assertStringContainsString('Admin → Banks', $reason);
    }

    public function test_an_empty_bank_directory_is_reported_as_such(): void
    {
        $this->bachsIsConfigured();
        Bank::query()->delete();

        $user = $this->user();
        [$wallet, $option] = $this->walletAndOption($user);
        $withdrawal = $this->requestWithdrawal($user, $wallet, $option);

        $problems = PayoutInstruction::problems($withdrawal->refresh());

        $this->assertCount(1, $problems);
        $this->assertStringContainsString('bank directory is empty', $problems[0]);
        $this->assertStringContainsString('Admin → Banks', $problems[0]);
    }

    public function test_the_payout_sheet_fills_in_the_bank_code_from_the_directory(): void
    {
        Bank::query()->create([
            'name' => 'GT BANK',
            'code' => '058',
            'tag' => 'gtbank',
            'country' => 'NG',
            'is_active' => true,
        ]);

        $user = $this->user();
        [$wallet, $option] = $this->walletAndOption($user);
        $withdrawal = $this->requestWithdrawal($user, $wallet, $option);
        $withdrawal->forceFill([
            'payout_details' => ['account_number' => '0123456789', 'bank_name' => 'GTBank'],
        ])->save();

        $response = $this->actingAs($this->admin('finance'), 'admin')
            ->post(route('admin.withdrawals.bulk.download'), [
                'ids' => [$withdrawal->id],
                'mark' => 'none',
            ])
            ->assertOk();

        $sheet = $this->sheetXml((string) $response->getContent());

        $this->assertStringContainsString('058', $sheet);
        $this->assertStringContainsString('GTBank', $sheet);
    }

    public function test_auto_pay_refuses_other_methods_and_currencies_without_calling_the_provider(): void
    {
        $this->bachsIsConfigured();
        Http::preventStrayRequests();
        Http::fake();

        $user = $this->user();
        $wallet = Wallet::query()->create([
            'user_id' => $user->id,
            'wallet_type' => WalletType::Referral,
            'currency' => 'NGN',
            'status' => 'active',
        ]);
        $wallet->forceFill(['balance_minor' => 1000000])->save();

        $paypal = WithdrawalOption::query()->create([
            'option_id' => 'paypal-'.Str::lower(Str::random(6)),
            'name' => 'PayPal',
            'fields' => ['account_number', 'bank_name'],
            'currency' => 'NGN',
            'tax' => 10,
            'min_withdrawal' => 0,
            'is_available' => true,
            'order' => 0,
        ]);

        $withdrawal = $this->requestWithdrawal($user, $wallet, $paypal);
        app(MarkWithdrawalsProcessing::class)->handle($this->admin('super_admin'), [$withdrawal->id]);

        $response = $this->actingAs($this->admin('finance'), 'admin')
            ->postJson(route('admin.withdrawals.auto_pay', $withdrawal->id))
            ->assertOk()
            ->assertJsonPath('result.ok', false)
            ->assertJsonPath('row.can_auto_pay', false);

        $this->assertStringContainsString('bank transfers', (string) $response->json('result.message'));
        $this->assertSame('processing', $withdrawal->refresh()->status->value);
        Http::assertNothingSent();
    }

    public function test_auto_pay_is_unavailable_until_a_provider_key_is_saved(): void
    {
        config(['trustlens.payment_gateways.bachs.secret_key' => null]);

        $user = $this->user();
        [$wallet, $option] = $this->walletAndOption($user);
        $withdrawal = $this->requestWithdrawal($user, $wallet, $option);
        app(MarkWithdrawalsProcessing::class)->handle($this->admin('super_admin'), [$withdrawal->id]);

        $this->actingAs($this->admin('finance'), 'admin')
            ->getJson(route('admin.withdrawals.data').'?status=processing')
            ->assertOk()
            ->assertJsonPath('auto_pay.available', false)
            ->assertJsonPath('rows.0.can_auto_pay', false)
            ->assertJsonPath('rows.0.auto_pay_reason', 'Bachs is not configured: save the BACHS_API_KEY on System settings → API keys & secrets.');

        $this->actingAs($this->admin('finance'), 'admin')
            ->postJson(route('admin.withdrawals.auto_pay', $withdrawal->id))
            ->assertOk()
            ->assertJsonPath('result.ok', false);

        $this->assertSame('processing', $withdrawal->refresh()->status->value);
    }

    public function test_auto_pay_all_pays_the_batch_and_defers_what_is_over_the_limit(): void
    {
        $this->bachsIsConfigured();

        Http::fake([
            '*/payouts/estimate' => Http::response(['gross_from_amount' => '460.00'], 200),
            '*/accounts/*' => Http::response([
                'id' => 'acct_test1',
                'fields' => ['payout_destination' => ['id' => 'pd_test1']],
                'configuration' => ['recipient' => ['capabilities' => ['payouts' => ['status' => 'active']]]],
            ], 200),
            '*/accounts' => Http::response(['id' => 'acct_test1'], 201),
            '*/balances' => Http::response(['balances' => [['currency' => 'NGN', 'available_balance' => '0.00']]], 200),
            '*/transfers' => Http::response(['id' => 'tr_test1'], 201),
            '*/payouts' => Http::response(['id' => 'payout_batch', 'status' => 'processing'], 201),
        ]);

        $ids = [];
        for ($i = 0; $i < 11; $i++) {
            $user = $this->user();
            [$wallet, $option] = $this->walletAndOption($user);
            $ids[] = $this->requestWithdrawal($user, $wallet, $option)->id;
        }

        app(MarkWithdrawalsProcessing::class)->handle($this->admin('super_admin'), $ids);

        $response = $this->actingAs($this->admin('finance'), 'admin')
            ->postJson(route('admin.withdrawals.auto_pay.all'), ['ids' => $ids])
            ->assertOk()
            ->assertJsonPath('attempted', 10)
            ->assertJsonPath('paid', 10);

        $this->assertCount(1, $response->json('deferred'));
        $this->assertSame(10, WithdrawalRequest::query()->whereIn('id', $ids)->where('status', 'paid')->count());
        $this->assertSame(1, WithdrawalRequest::query()->whereIn('id', $ids)->where('status', 'processing')->count());
        $this->assertStringContainsString('1 left for the next run', (string) $response->json('message'));
    }

    public function test_payout_status_records_a_late_provider_failure_without_unpaying_the_request(): void
    {
        $this->bachsIsConfigured();

        $user = $this->user();
        [$wallet, $option] = $this->walletAndOption($user);
        $withdrawal = $this->requestWithdrawal($user, $wallet, $option);
        app(SettleWithdrawal::class)->handle($this->admin('super_admin'), $withdrawal, 'paid', 'payout_test9', null);
        $withdrawal->refresh()->forceFill([
            'auto_provider' => 'bachs',
            'auto_pay_status' => 'accepted',
            'auto_pay_reference' => 'payout_test9',
        ])->save();

        Http::fake([
            '*/payouts/payout_test9' => Http::response(['id' => 'payout_test9', 'status' => 'failed'], 200),
        ]);

        $this->actingAs($this->admin('finance'), 'admin')
            ->getJson(route('admin.withdrawals.payout_status', $withdrawal->id))
            ->assertOk()
            ->assertJsonPath('payout.reached', true)
            ->assertJsonPath('payout.status', 'failed')
            ->assertJsonPath('row.auto.status', 'failed');

        $withdrawal->refresh();
        $this->assertSame('paid', $withdrawal->status->value);
        $this->assertSame('failed', $withdrawal->auto_pay_status);
        $this->assertSame(1, AuditLog::query()->where('action', 'withdrawal.payout_failed_after_payment')->count());
    }

    public function test_batch_and_auto_pay_endpoints_are_permission_guarded(): void
    {
        $withdrawal = $this->requestWithdrawal($this->user());
        $moderator = $this->admin('moderator');

        $this->actingAs($moderator, 'admin')
            ->postJson(route('admin.withdrawals.bulk.processing'), ['ids' => [$withdrawal->id]])
            ->assertForbidden();
        $this->actingAs($moderator, 'admin')
            ->postJson(route('admin.withdrawals.bulk.reject'), ['ids' => [$withdrawal->id], 'reason' => 'No.'])
            ->assertForbidden();
        $this->actingAs($moderator, 'admin')
            ->post(route('admin.withdrawals.bulk.download'), ['ids' => [$withdrawal->id], 'mark' => 'processing'])
            ->assertForbidden();
        $this->actingAs($moderator, 'admin')
            ->postJson(route('admin.withdrawals.bulk.paid'), ['ids' => [$withdrawal->id]])
            ->assertForbidden();
        $this->actingAs($moderator, 'admin')
            ->postJson(route('admin.withdrawals.auto_pay', $withdrawal->id))
            ->assertForbidden();
        $this->actingAs($moderator, 'admin')
            ->postJson(route('admin.withdrawals.auto_pay.all'), ['ids' => [$withdrawal->id]])
            ->assertForbidden();
        $this->actingAs($moderator, 'admin')
            ->getJson(route('admin.withdrawals.payout_status', $withdrawal->id))
            ->assertForbidden();

        // Signed out, too.
        auth('admin')->logout();
        $this->postJson(route('admin.withdrawals.bulk.processing'), ['ids' => [$withdrawal->id]])
            ->assertRedirect(route('admin.login'));
    }

    public function test_the_console_shell_exposes_the_batch_and_auto_pay_endpoints(): void
    {
        $this->actingAs($this->admin('finance'), 'admin')
            ->get(route('admin.withdrawals.index'))
            ->assertOk()
            ->assertSee('wdBulk', false)
            ->assertSee('wdSelectAll', false)
            ->assertSee('wdBulkAutoReason', false)
            ->assertSee('wd-auto-blocked', false)
            ->assertSee('autoPayAll', false)
            ->assertSee('bulkReject', false)
            ->assertSee('payoutStatus', false)
            ->assertSee('Download &amp; mark paid', false);
    }

    /**
     * The first worksheet's XML, however the entry was stored.
     *
     * `ext-zip` is used when it is installed (the production path); otherwise the
     * writer stores its entries uncompressed and the bytes are already readable.
     */
    private function sheetXml(string $bytes): string
    {
        if (class_exists(\ZipArchive::class)) {
            $path = tempnam(sys_get_temp_dir(), 'xlsx');

            if ($path !== false) {
                file_put_contents($path, $bytes);
                $zip = new \ZipArchive();

                if ($zip->open($path) === true) {
                    $xml = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
                    $zip->close();
                    @unlink($path);

                    if ($xml !== '') {
                        return $xml;
                    }
                } else {
                    @unlink($path);
                }
            }
        }

        return $bytes;
    }

    /** A Bachs secret key and the NGN bank behind the fixture payout details. */
    private function bachsIsConfigured(): void
    {
        config([
            'trustlens.payment_gateways.bachs.secret_key' => 'sk_test_bachs',
            'trustlens.payment_gateways.bachs.base_url' => 'https://sandbox-api.bachs.io/v1',
        ]);

        Bank::query()->firstOrCreate(
            ['country' => 'NG', 'code' => '058'],
            ['name' => 'GTBank', 'is_active' => true],
        );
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
