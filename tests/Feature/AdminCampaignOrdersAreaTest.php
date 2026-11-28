<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\Country;
use App\Models\LedgerEntry;
use App\Models\Notification;
use App\Models\Transaction;
use App\Models\User;
use App\Models\UserCampaignOrder;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Admin console → Campaign requests: the dedicated review queue that replaced
 * the generic `/admin/modules/campaign-orders` CRUD screen, its JSON endpoints
 * and the approval/refund hand-off to DecideCampaignOrder.
 */
class AdminCampaignOrdersAreaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Country::query()->firstOrCreate(['code' => 'NG'], [
            'name' => 'Nigeria',
            'default_currency' => 'NGN',
            'is_available' => true,
        ]);
    }

    public function test_the_generic_module_is_gone_and_the_old_url_redirects(): void
    {
        $this->assertNull(config('admin.modules.campaign-orders'));

        foreach (['super_admin', 'moderator'] as $role) {
            $this->actingAs($this->admin($role), 'admin')
                ->get('/admin/modules/campaign-orders')
                ->assertRedirect(route('admin.campaigns.index'));
        }
    }

    public function test_the_area_requires_an_admin_session(): void
    {
        $order = $this->order($this->user());

        $this->get(route('admin.campaigns.index'))->assertRedirect(route('admin.login'));
        $this->getJson(route('admin.campaigns.data'))->assertRedirect(route('admin.login'));
        $this->getJson(route('admin.campaigns.show', $order->id))->assertRedirect(route('admin.login'));
        $this->postJson(route('admin.campaigns.decide', $order->id), [])->assertRedirect(route('admin.login'));
    }

    public function test_moderation_roles_may_open_it_and_others_may_not(): void
    {
        foreach (['super_admin', 'admin', 'moderator'] as $role) {
            $this->actingAs($this->admin($role), 'admin')
                ->get(route('admin.campaigns.index'))
                ->assertOk()
                ->assertSee('window.TL_CAMPAIGNS', false)
                ->assertSee('js/admin/campaigns.js', false)
                ->assertSee('Campaign requests');
        }

        foreach (['content_admin', 'finance'] as $role) {
            $this->actingAs($this->admin($role), 'admin')
                ->get(route('admin.campaigns.index'))
                ->assertForbidden();

            $this->actingAs($this->admin($role), 'admin')
                ->getJson(route('admin.campaigns.data'))
                ->assertForbidden();
        }
    }

    public function test_the_queue_lists_pending_requests_with_budget_maths_and_filters(): void
    {
        $user = $this->user();
        $pending = $this->order($user, ['campaign_name' => 'Grow the shop page']);
        $approved = $this->order($user, ['campaign_name' => 'Launch teaser']);
        $approved->forceFill(['status' => 'approved', 'reviewed_at' => now()])->save();

        $admin = $this->admin('moderator');

        $response = $this->actingAs($admin, 'admin')
            ->getJson(route('admin.campaigns.data'))
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('rows.0.id', $pending->id)
            ->assertJsonPath('rows.0.status', 'pending')
            ->assertJsonPath('rows.0.status_label', 'Awaiting Decision')
            ->assertJsonPath('rows.0.can_decide', true)
            ->assertJsonPath('rows.0.user.name', 'Campaign Tester')
            ->assertJsonPath('rows.0.platform_label', 'Instagram')
            ->assertJsonPath('rows.0.action_label', 'Followers')
            ->assertJsonPath('rows.0.quantity', 250)
            ->assertJsonPath('filters.status', 'pending')
            ->assertJsonStructure([
                'rows' => [[
                    'id', 'user' => ['name', 'username', 'email', 'href'], 'campaign_name', 'platform', 'platform_label',
                    'action', 'action_label', 'quantity', 'unit_price', 'subtotal', 'fee', 'fee_percent', 'total',
                    'currency', 'debited', 'status', 'status_label', 'status_tone', 'created_at', 'refund' => ['refund', 'retained', 'currency'],
                    'ad', 'can_decide',
                ]],
                'meta' => ['current_page', 'last_page', 'per_page', 'total', 'from', 'to'],
                'stats' => [['label', 'value', 'hint']],
                'status_counts' => ['all', 'pending', 'approved', 'rejected'],
            ]);

        // NGN 20.00 × 250 = NGN 5,000.00 budget, 10% fee → NGN 5,500.00 charged.
        $this->assertSame('20.00', $response->json('rows.0.unit_price'));
        $this->assertSame('5,000.00', $response->json('rows.0.subtotal'));
        $this->assertSame('500.00', $response->json('rows.0.fee'));
        $this->assertSame('5,500.00', $response->json('rows.0.total'));
        $this->assertSame('NGN', $response->json('rows.0.currency'));
        $this->assertSame('5,000.00', $response->json('rows.0.refund.refund'), 'the rejection preview excludes the fee');
        $this->assertSame('500.00', $response->json('rows.0.refund.retained'));
        $this->assertSame(1, $response->json('status_counts.pending'));
        $this->assertSame(1, $response->json('status_counts.approved'));
        $this->assertSame(2, $response->json('status_counts.all'));

        $this->actingAs($admin, 'admin')
            ->getJson(route('admin.campaigns.data').'?status=all')
            ->assertJsonPath('meta.total', 2);

        $this->actingAs($admin, 'admin')
            ->getJson(route('admin.campaigns.data').'?status=approved')
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('rows.0.id', $approved->id);

        $this->actingAs($admin, 'admin')
            ->getJson(route('admin.campaigns.data').'?q=grow+the+shop&status=all')
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('rows.0.id', $pending->id);

        $this->actingAs($admin, 'admin')
            ->getJson(route('admin.campaigns.data').'?q=campaign-tester')
            ->assertJsonPath('meta.total', 1);

        $this->actingAs($admin, 'admin')
            ->getJson(route('admin.campaigns.data').'?platform=instagram&status=all')
            ->assertJsonPath('meta.total', 2);

        $this->actingAs($admin, 'admin')
            ->getJson(route('admin.campaigns.data').'?platform=tiktok&status=all')
            ->assertJsonPath('meta.total', 0);

        // Unknown filter values fall back to the defaults instead of leaking through.
        $this->actingAs($admin, 'admin')
            ->getJson(route('admin.campaigns.data').'?status=hacked&sort=bogus&from=not-a-date')
            ->assertJsonPath('filters.status', 'pending')
            ->assertJsonPath('filters.sort', 'newest')
            ->assertJsonPath('filters.from', '');
    }

    public function test_approving_publishes_a_live_task_and_notifies_the_user(): void
    {
        $user = $this->user();
        $order = $this->order($user);
        $this->wallet($user);
        $this->debit($order);

        $this->actingAs($this->admin('moderator'), 'admin')
            ->postJson(route('admin.campaigns.decide', $order->id), [
                'decision' => 'approved',
                'note' => 'Target link verified.',
                'confirm' => true,
            ])
            ->assertOk()
            ->assertJsonPath('row.status', 'approved')
            ->assertJsonPath('row.can_decide', false)
            ->assertJsonPath('row.ad.status', 'active');

        $order->refresh();
        $this->assertSame('approved', $order->status);
        $this->assertSame('Target link verified.', $order->admin_note);
        $this->assertNotNull($order->reviewed_at);
        $this->assertNull($order->refunded_at);

        $this->assertDatabaseHas('ads', [
            'user_campaign_order_id' => $order->id,
            'title' => 'Grow my page',
            'status' => 'active',
        ]);

        $this->assertSame(
            'approved',
            Transaction::query()->where('reference', 'campaign-order:'.$order->id)->value('status'),
        );
        $this->assertDatabaseHas('notifications', ['notification_key' => 'campaign-order-decision-'.$order->id]);
        $this->assertSame(1, AuditLog::query()->where('action', 'campaign_order.approved')->where('entity_id', (string) $order->id)->count());
        $this->assertSame(0, LedgerEntry::query()->where('entry_type', 'campaign_order_refund')->count(), 'approval never refunds');

        // A reviewed order cannot be reviewed twice.
        $this->actingAs($this->admin('moderator'), 'admin')
            ->postJson(route('admin.campaigns.decide', $order->id), ['decision' => 'approved', 'confirm' => true])
            ->assertStatus(422)
            ->assertJsonPath('message', 'This campaign order has already been reviewed.');
    }

    public function test_rejecting_refunds_only_the_campaign_budget_to_the_top_up_wallet(): void
    {
        $user = $this->user();
        $order = $this->order($user);
        $wallet = $this->wallet($user);
        $this->debit($order);

        $this->assertSame(450000, (int) $wallet->fresh()->balance_minor, 'the order charge left the wallet');

        $this->actingAs($this->admin('super_admin'), 'admin')
            ->postJson(route('admin.campaigns.decide', $order->id), [
                'decision' => 'rejected',
                'note' => 'The target link is private.',
                'confirm' => true,
            ])
            ->assertOk()
            ->assertJsonPath('row.status', 'rejected')
            ->assertJsonPath('row.refund.refund', '5,000.00')
            ->assertJsonPath('row.refund.retained', '500.00')
            ->assertJsonPath('message', 'Campaign rejected. 5,000.00 NGN returned to the top-up wallet; the 500.00 NGN service fee is non-refundable.');

        $order->refresh();
        $this->assertSame('rejected', $order->status);
        $this->assertNotNull($order->refunded_at);
        $this->assertSame('The target link is private.', $order->admin_note);

        $refund = LedgerEntry::query()->where('idempotency_key', 'campaign-order:'.$order->id.':refund')->firstOrFail();
        $this->assertSame('campaign_order_refund', $refund->entry_type);
        $this->assertSame('credit', $refund->direction->value);
        $this->assertSame('posted', $refund->status->value);
        $this->assertSame(500000, (int) $refund->amount_minor, 'only the task budget comes back');

        $metadata = $refund->metadata;
        $this->assertSame(500000, (int) $metadata['refund_minor']);
        $this->assertSame(50000, (int) $metadata['retained_service_fee_minor']);
        $this->assertSame('NGN', $metadata['refund_currency']);

        // The service fee stays with the platform: 450000 + 500000, not + 550000.
        $this->assertSame(950000, (int) $wallet->fresh()->balance_minor);

        $this->assertSame(
            'rejected',
            Transaction::query()->where('reference', 'campaign-order:'.$order->id)->value('status'),
        );
        $this->assertSame(
            'completed',
            Transaction::query()->where('reference', 'campaign-order-refund:'.$order->id)->value('status'),
        );

        $notification = Notification::query()->where('notification_key', 'campaign-order-decision-'.$order->id)->firstOrFail();
        $this->assertStringContainsString('top-up wallet', (string) $notification->body);
        $this->assertStringContainsString('non-refundable', (string) $notification->body);
        $this->assertSame(500000, (int) $notification->data['refund_minor']);

        $audit = AuditLog::query()->where('action', 'campaign_order.rejected')->where('entity_id', (string) $order->id)->firstOrFail();
        $this->assertSame(500000, (int) $audit->after_values['refund_minor']);
        $this->assertSame(50000, (int) $audit->after_values['retained_service_fee_minor']);
    }

    public function test_rejection_refunds_the_converted_budget_when_the_wallet_currency_differs(): void
    {
        $user = $this->user();
        // Priced in USD (1,000.00 budget + 100.00 fee), debited as NGN 150.00.
        $order = $this->order($user, [
            'currency' => 'USD',
            'debited_amount_minor' => 15000,
            'debited_currency' => 'NGN',
        ]);
        $wallet = $this->wallet($user);
        $this->debit($order, 15000);

        $this->actingAs($this->admin('moderator'), 'admin')
            ->postJson(route('admin.campaigns.decide', $order->id), [
                'decision' => 'rejected',
                'note' => 'Not eligible.',
                'confirm' => true,
            ])
            ->assertOk();

        $refund = LedgerEntry::query()->where('idempotency_key', 'campaign-order:'.$order->id.':refund')->firstOrFail();
        // 15000 × (500000 / 550000) = 13636, so the retained fee stays 1364.
        $this->assertSame(13636, (int) $refund->amount_minor);
        $this->assertSame(1364, (int) $refund->metadata['retained_service_fee_minor']);
        $this->assertSame(15000, (int) $refund->amount_minor + (int) $refund->metadata['retained_service_fee_minor']);
        $this->assertSame(1000000 - 15000 + 13636, (int) $wallet->fresh()->balance_minor);
    }

    public function test_decisions_require_confirmation_a_valid_decision_and_a_reason_to_reject(): void
    {
        $order = $this->order($this->user());
        $admin = $this->admin('moderator');

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.campaigns.decide', $order->id), ['decision' => 'approved'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['confirm']);

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.campaigns.decide', $order->id), ['decision' => 'paid', 'confirm' => true])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['decision']);

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.campaigns.decide', $order->id), ['decision' => 'rejected', 'confirm' => true])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['note']);

        $this->assertSame('pending', $order->refresh()->status);

        $this->actingAs($admin, 'admin')
            ->getJson(route('admin.campaigns.show', 999999))
            ->assertNotFound();
    }

    public function test_the_request_drawer_returns_the_breakdown_refund_preview_and_context(): void
    {
        $user = $this->user();
        $order = $this->order($user);
        $wallet = $this->wallet($user);
        $this->debit($order);

        $response = $this->actingAs($this->admin('moderator'), 'admin')
            ->getJson(route('admin.campaigns.show', $order->id))
            ->assertOk()
            ->assertJsonPath('order.id', $order->id)
            ->assertJsonPath('order.can_decide', true)
            ->assertJsonPath('order.campaign_name', 'Grow my page')
            ->assertJsonPath('order.platform_label', 'Instagram')
            ->assertJsonPath('order.target_url', 'https://instagram.com/tlstore')
            ->assertJsonPath('wallet.balance', '4,500.00')
            ->assertJsonPath('wallet.currency', 'NGN')
            ->assertJsonPath('user_history.orders', 1)
            ->assertJsonPath('user_history.pending', 1)
            ->assertJsonStructure([
                'order' => ['id', 'status', 'breakdown' => [['label', 'value']], 'refund' => ['refund', 'retained', 'currency'], 'refund_note', 'refunded_at', 'ad'],
                'wallet' => ['balance', 'currency', 'status'],
                'user_history' => ['orders', 'pending', 'approved', 'rejected', 'refunded', 'currency'],
                'activity',
            ]);

        $labels = collect($response->json('order.breakdown'))->pluck('value', 'label')->all();
        $this->assertSame('5,000.00', $labels['Campaign budget']);
        $this->assertSame('5,500.00', $labels['Charged total']);
        $this->assertStringContainsString('5,000.00 NGN', $response->json('order.refund_note'));
        $this->assertStringContainsString('non-refundable', $response->json('order.refund_note'));
        $this->assertNull($response->json('order.ad'));
        $this->assertSame([], $response->json('activity'));

        // Approving links the live ad and leaves an audit trail in the drawer.
        $this->actingAs($this->admin('super_admin'), 'admin')
            ->postJson(route('admin.campaigns.decide', $order->id), ['decision' => 'approved', 'confirm' => true])
            ->assertOk();

        $this->actingAs($this->admin('moderator'), 'admin')
            ->getJson(route('admin.campaigns.show', $order->id))
            ->assertOk()
            ->assertJsonPath('order.can_decide', false)
            ->assertJsonPath('order.ad.status', 'active')
            ->assertJsonPath('activity.0.action', 'campaign_order.approved');
    }

    public function test_the_dashboard_points_campaign_requests_at_the_new_workspace(): void
    {
        $this->order($this->user());

        $this->actingAs($this->admin('super_admin'), 'admin')
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee(route('admin.campaigns.index'), false)
            ->assertDontSee('/admin/modules/campaign-orders', false);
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
            'full_name' => 'Campaign Tester',
            'username' => 'campaign-tester-'.$counter,
            'email' => 'campaign-tester-'.$counter.'@example.test',
            'country_code' => 'NG',
            'preferred_currency' => 'NGN',
            'wallet_currency' => 'NGN',
            'role' => 'reviewer',
            'status' => 'active',
        ]);
    }

    private function wallet(User $user): Wallet
    {
        $wallet = Wallet::query()->create([
            'user_id' => $user->id,
            'wallet_type' => 'topup_fund',
            'currency' => 'NGN',
            'status' => 'active',
        ]);
        $wallet->forceFill(['balance_minor' => 1000000])->save();

        return $wallet;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function order(User $user, array $overrides = []): UserCampaignOrder
    {
        static $counter = 0;
        $counter++;

        return UserCampaignOrder::query()->create(array_merge([
            'user_id' => $user->id,
            'campaign_name' => 'Grow my page',
            'platform' => 'instagram',
            'action' => 'followers',
            'quantity' => 250,
            'target_url' => 'https://instagram.com/tlstore',
            'instructions' => 'Follow the page and stay for a week.',
            'currency' => 'NGN',
            'unit_price_minor' => 2000,
            'subtotal_minor' => 500000,
            'service_fee_percent' => 10,
            'service_fee_minor' => 50000,
            'total_minor' => 550000,
            'debited_amount_minor' => 550000,
            'debited_currency' => 'NGN',
            'status' => 'pending',
            'idempotency_key' => 'campaign-order-'.$counter.'-'.Str::lower(Str::random(6)),
        ], $overrides));
    }

    private function debit(UserCampaignOrder $order, ?int $amount = null): void
    {
        $wallet = Wallet::query()
            ->where('user_id', $order->user_id)
            ->where('wallet_type', 'topup_fund')
            ->firstOrFail();

        LedgerEntry::query()->create([
            'wallet_id' => $wallet->id,
            'entry_type' => 'campaign_order_debit',
            'direction' => 'debit',
            'amount_minor' => $amount ?? (int) $order->debited_amount_minor,
            'status' => 'posted',
            'source_type' => 'user_campaign_order',
            'source_id' => $order->id,
            'idempotency_key' => 'campaign-order:'.$order->id.':debit',
            'available_at' => now(),
            'posted_at' => now(),
        ]);
    }
}
