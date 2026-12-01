<?php

namespace Tests\Feature;

use App\Models\Ad;
use App\Models\AdShareEvent;
use App\Models\AdShareTask;
use App\Models\Admin;
use App\Models\App as StoreApp;
use App\Models\AppReviewCampaign;
use App\Models\AuditLog;
use App\Models\Country;
use App\Models\LedgerEntry;
use App\Models\ManualDepositSubmission;
use App\Models\ModerationDecision;
use App\Models\Notification;
use App\Models\PaymentIntent;
use App\Models\ReviewAnswer;
use App\Models\ReviewQuestion;
use App\Models\ReviewSubmission;
use App\Models\ReviewTask;
use App\Models\ReviewTemplate;
use App\Models\ReviewTemplateVersion;
use App\Models\RiskSignal;
use App\Models\SubscriptionGroup;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Models\UserSubscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The four screens that replaced generic module CRUD:
 *   /admin/subscription-groups, /admin/deposits, /admin/reviews, /admin/ad-shares.
 *
 * Every decision route is checked for the two guarantees the task asked for:
 * the wallet/ledger side-effect happens in the shared domain action, and the
 * user receives a notification for each outcome (approve and reject).
 */
class AdminModerationQueuesTest extends TestCase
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

    // -----------------------------------------------------------------------
    // Modules retired
    // -----------------------------------------------------------------------

    public function test_the_four_generic_modules_are_gone_and_old_urls_redirect(): void
    {
        foreach (['subscription-groups', 'deposit-moderation', 'review-moderation', 'share-moderation'] as $module) {
            $this->assertNull(config('admin.modules.'.$module), $module.' is still a generic module.');
            $this->assertArrayNotHasKey($module, config('admin_permissions.modules'));
        }

        $admin = $this->admin('super_admin');

        $this->actingAs($admin, 'admin')
            ->get('/admin/modules/subscription-groups')
            ->assertRedirect(route('admin.subscription-groups.index'));
        $this->actingAs($admin, 'admin')
            ->get('/admin/modules/subscription-groups/create')
            ->assertRedirect(route('admin.subscription-groups.index'));
        $this->actingAs($admin, 'admin')
            ->get('/admin/modules/subscription-groups/9/edit')
            ->assertRedirect(route('admin.subscription-groups.index', ['edit' => 9]));
        $this->actingAs($admin, 'admin')
            ->get('/admin/modules/deposit-moderation')
            ->assertRedirect(route('admin.deposits.index'));
        $this->actingAs($admin, 'admin')
            ->get('/admin/modules/review-moderation')
            ->assertRedirect(route('admin.reviews.index'));
        $this->actingAs($admin, 'admin')
            ->get('/admin/modules/share-moderation')
            ->assertRedirect(route('admin.ad-shares.index'));

    }

    public function test_the_sidebar_and_dashboard_point_at_the_new_pages(): void
    {
        $admin = $this->admin('super_admin');

        $dashboard = $this->actingAs($admin, 'admin')->get(route('admin.dashboard'))->assertOk();

        foreach (['admin/deposits', 'admin/reviews', 'admin/ad-shares', 'admin/subscription-groups'] as $path) {
            $dashboard->assertSee($path, false);
        }
        foreach (['deposit-moderation', 'review-moderation', 'share-moderation'] as $module) {
            $dashboard->assertDontSee('modules/'.$module, false);
        }

        $groups = $this->actingAs($admin, 'admin')->get(route('admin.subscription-groups.index'))
            ->assertOk()
            ->assertSee('window.TL_GROUPS', false)
            ->assertSee('js/admin/subscription-groups.js', false);
        $groups->assertSee(route('admin.subscription-groups.index'), false);
        $groups->assertSee(route('admin.reviews.index'), false);
        $groups->assertDontSee('modules/subscription-groups', false);
    }

    // -----------------------------------------------------------------------
    // Manual deposits
    // -----------------------------------------------------------------------

    public function test_the_deposit_queue_requires_an_admin_session_and_the_finance_roles(): void
    {
        $deposit = $this->deposit($this->user());

        $this->get(route('admin.deposits.index'))->assertRedirect(route('admin.login'));
        $this->getJson(route('admin.deposits.data'))->assertRedirect(route('admin.login'));
        $this->getJson(route('admin.deposits.show', $deposit->id))->assertRedirect(route('admin.login'));
        $this->postJson(route('admin.deposits.decide', $deposit->id), [])->assertRedirect(route('admin.login'));

        foreach (['super_admin', 'admin', 'finance'] as $role) {
            $this->actingAs($this->admin($role), 'admin')
                ->get(route('admin.deposits.index'))
                ->assertOk()
                ->assertSee('window.TL_MOD_QUEUE', false)
                ->assertSee('js/admin/moderation-queues.js', false)
                ->assertSee('mq-drawer', false)
                ->assertSee('.mq-hero', false);
        }

        foreach (['content_admin', 'moderator'] as $role) {
            $this->actingAs($this->admin($role), 'admin')->get(route('admin.deposits.index'))->assertForbidden();
            $this->actingAs($this->admin($role), 'admin')->getJson(route('admin.deposits.data'))->assertForbidden();
        }
    }

    public function test_the_deposit_queue_reports_stats_counts_and_filters(): void
    {
        $alice = $this->user('Alice Doe', 'alice');
        $bob = $this->user('Bob Doe', 'bob');

        $pending = $this->deposit($alice, ['amount_minor' => 500000, 'bank_reference' => 'BANK-ALPHA']);
        $this->deposit($bob, ['amount_minor' => 250000, 'currency' => 'USD', 'bank_reference' => 'BANK-BETA']);
        $approved = $this->deposit($alice, ['bank_reference' => 'BANK-GAMMA']);
        $approved->update(['status' => 'approved', 'reviewed_at' => now()]);
        $rejected = $this->deposit($bob, ['bank_reference' => 'BANK-DELTA']);
        $rejected->update(['status' => 'rejected', 'reviewed_at' => now()]);

        $admin = $this->admin('finance');
        $payload = $this->actingAs($admin, 'admin')->getJson(route('admin.deposits.data'))->assertOk()->json();

        $this->assertSame(2, $payload['meta']['total'], 'The default queue only lists deposits awaiting review.');
        $this->assertSame(['pending', 'approved', 'rejected', 'value'], array_column($payload['stats'], 'key'));
        $this->assertSame(['all' => 4, 'submitted' => 2, 'approved' => 1, 'rejected' => 1], $payload['status_counts']);
        $this->assertSame('', $payload['filters']['currency']);
        $this->assertSame(['NGN', 'USD'], $payload['currencies']);
        $this->assertSame('2,500.00 USD', $payload['rows'][0]['amount']);
        $this->assertTrue($payload['rows'][0]['can_decide']);

        // Oldest first keeps the queue ordered by waiting time.
        $this->assertEqualsCanonicalizing([$pending->id, $pending->id + 1], array_column($payload['rows'], 'id'));

        $all = $this->actingAs($admin, 'admin')
            ->getJson(route('admin.deposits.data', ['status' => 'all', 'sort' => 'amount']))
            ->json();
        $this->assertSame(4, $all['meta']['total']);
        $this->assertSame('NGN', $all['rows'][0]['currency']);
        $this->assertSame(500000, $all['rows'][0]['amount_minor']);

        $search = $this->actingAs($admin, 'admin')
            ->getJson(route('admin.deposits.data', ['q' => 'BANK-ALPHA']))
            ->json();
        $this->assertSame(1, $search['meta']['total']);
        $this->assertSame('Alice Doe', $search['rows'][0]['title']);

        $byCurrency = $this->actingAs($admin, 'admin')
            ->getJson(route('admin.deposits.data', ['currency' => 'USD']))
            ->json();
        $this->assertSame(1, $byCurrency['meta']['total']);
        $this->assertSame('USD', $byCurrency['rows'][0]['currency']);

        $decided = $this->actingAs($admin, 'admin')
            ->getJson(route('admin.deposits.data', ['status' => 'rejected', 'sort' => 'newest']))
            ->json();
        $this->assertSame(1, $decided['meta']['total']);
        $this->assertFalse($decided['rows'][0]['can_decide']);
        $this->assertSame('Rejected', $decided['rows'][0]['status_label']);

        $record = $this->actingAs($admin, 'admin')
            ->getJson(route('admin.deposits.show', $approved->id))
            ->assertOk()
            ->json('record');
        $this->assertSame('Approved', $record['status_label']);
        $this->assertSame(['Deposit', 'User', 'Decision'], array_column($record['sections'], 'title'));
        $this->assertFalse($record['can_decide']);
    }

    public function test_approving_a_deposit_credits_the_wallet_notifies_the_user_and_audits(): void
    {
        $user = $this->user('Carol Dip', 'carol');
        $deposit = $this->deposit($user, ['amount_minor' => 750000, 'bank_reference' => 'TRX-9001']);
        $admin = $this->admin('finance');

        $response = $this->actingAs($admin, 'admin')
            ->postJson(route('admin.deposits.decide', $deposit->id), ['decision' => 'approved'])
            ->assertOk()
            ->assertJsonPath('record.status', 'approved')
            ->json();

        $this->assertStringContainsString('notified', $response['message']);
        $this->assertSame('approved', $deposit->refresh()->status);
        $this->assertSame('paid', $deposit->paymentIntent->refresh()->status->value);

        $this->assertDatabaseHas('ledger_entries', [
            'entry_type' => 'manual_topup',
            'direction' => 'credit',
            'amount_minor' => 750000,
        ]);
        $this->assertSame(1, LedgerEntry::query()->where('entry_type', 'manual_topup')->count());

        $notification = Notification::query()
            ->where('user_id', $user->id)
            ->where('type', 'manual_deposit_decision')
            ->firstOrFail();
        $this->assertSame('Top-up approved', $notification->title);
        $this->assertSame('approved', $notification->data['status']);

        $this->assertDatabaseHas('audit_logs', [
            'actor_admin_id' => $admin->id,
            'action' => 'manual_deposit.approved',
            'entity_type' => 'manual_deposit_submission',
            'entity_id' => (string) $deposit->id,
        ]);
    }

    public function test_rejecting_a_deposit_requires_a_reason_and_notifies_the_user(): void
    {
        $user = $this->user('Dan Dip', 'dan');
        $deposit = $this->deposit($user, ['bank_reference' => 'TRX-7331']);
        $admin = $this->admin('finance');

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.deposits.decide', $deposit->id), ['decision' => 'rejected'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('reason');

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.deposits.decide', $deposit->id), ['decision' => 'rejected', 'reason' => 'The bank reference does not match any credit.'])
            ->assertOk()
            ->assertJsonPath('record.status', 'rejected');

        $this->assertSame('rejected', $deposit->refresh()->status);
        $this->assertSame('failed', $deposit->paymentIntent->refresh()->status->value);
        $this->assertSame(0, LedgerEntry::query()->count());

        $notification = Notification::query()->where('user_id', $user->id)->where('type', 'manual_deposit_decision')->firstOrFail();
        $this->assertSame('Top-up not approved', $notification->title);
        $this->assertStringContainsString('bank reference does not match', $notification->body);
        $this->assertDatabaseHas('audit_logs', ['action' => 'manual_deposit.rejected']);
    }

    public function test_a_decided_deposit_cannot_be_decided_again(): void
    {
        $deposit = $this->deposit($this->user());
        $admin = $this->admin('finance');

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.deposits.decide', $deposit->id), ['decision' => 'approved'])
            ->assertOk();

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.deposits.decide', $deposit->id), ['decision' => 'approved'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'This deposit has already been reviewed.');

        $this->assertSame(1, Notification::query()->where('user_id', $deposit->user_id)->where('type', 'manual_deposit_decision')->count());
    }

    public function test_the_deposit_proof_route_streams_inline_and_only_downloads_on_request(): void
    {
        Storage::fake('local');

        $admin = $this->admin('finance');
        $withProof = $this->deposit($this->user(), ['proof_storage_path' => 'proofs/deposit.png']);
        $withoutProof = $this->deposit($this->user());
        Storage::disk('local')->put('proofs/deposit.png', 'png-bytes');

        // The queue previews the upload, so the default answer is inline…
        $inline = $this->actingAs($admin, 'admin')
            ->get(route('admin.deposits.proof', $withProof->id))
            ->assertOk();
        $this->assertStringStartsWith('inline', (string) $inline->headers->get('content-disposition'));
        $this->assertStringContainsString('deposit.png', (string) $inline->headers->get('content-disposition'));

        // …and `download=1` is the explicit save from the preview dialog.
        $attachment = $this->actingAs($admin, 'admin')
            ->get(route('admin.deposits.proof', ['deposit' => $withProof->id, 'download' => 1]))
            ->assertOk();
        $this->assertStringStartsWith('attachment', (string) $attachment->headers->get('content-disposition'));

        $this->actingAs($admin, 'admin')
            ->get(route('admin.deposits.proof', $withoutProof->id))
            ->assertNotFound();

        $this->actingAs($this->admin('moderator'), 'admin')
            ->get(route('admin.deposits.proof', $withProof->id))
            ->assertForbidden();
    }

    public function test_the_deposit_record_advertises_an_inline_preview_and_a_download_for_the_proof(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('proofs/deposit.png', 'png-bytes');

        $deposit = $this->deposit($this->user(), ['proof_storage_path' => 'proofs/deposit.png']);

        $record = $this->actingAs($this->admin('finance'), 'admin')
            ->getJson(route('admin.deposits.show', $deposit->id))
            ->assertOk()
            ->json('record');

        $this->assertCount(1, $record['evidence']);
        $proof = $record['evidence'][0];
        $this->assertSame('Payment proof', $proof['label']);
        $this->assertSame(route('admin.deposits.proof', $deposit->id), $proof['url']);
        $this->assertSame(
            route('admin.deposits.proof', ['deposit' => $deposit->id, 'download' => 1]),
            $proof['download_url']
        );
        $this->assertSame('image', $proof['type'], 'A png is previewed, not downloaded.');
        $this->assertSame('9 B', $proof['size']);
    }

    // -----------------------------------------------------------------------
    // App reviews
    // -----------------------------------------------------------------------

    public function test_the_review_queue_role_gate_lists_pending_reviews_and_filters(): void
    {
        $reviewer = $this->user('Erin Reviewer', 'erin');
        $pending = $this->reviewSubmission('Piggy Bank', $reviewer, 'pending_review');
        $decided = $this->reviewSubmission('Piggy Bank', $reviewer, 'approved', 'approved');
        $this->reviewSubmission('Coin Vault', $reviewer, 'pending_review');

        foreach (['super_admin', 'admin', 'moderator'] as $role) {
            $this->actingAs($this->admin($role), 'admin')
                ->get(route('admin.reviews.index'))
                ->assertOk()
                ->assertSee('window.TL_MOD_QUEUE', false);
        }
        foreach (['finance', 'content_admin'] as $role) {
            $this->actingAs($this->admin($role), 'admin')->get(route('admin.reviews.index'))->assertForbidden();
            $this->actingAs($this->admin($role), 'admin')->getJson(route('admin.reviews.data'))->assertForbidden();
        }

        $admin = $this->admin('moderator');

        $queue = $this->actingAs($admin, 'admin')->getJson(route('admin.reviews.data'))->assertOk()->json();
        $this->assertSame(2, $queue['meta']['total']);
        $this->assertSame(['all' => 3, 'pending_review' => 2, 'approved' => 1, 'rejected' => 0], $queue['status_counts']);
        $this->assertSame(['pending', 'approved', 'rejected', 'value'], array_column($queue['stats'], 'key'));
        $this->assertSame('Piggy Bank', $queue['rows'][0]['title']);
        $this->assertSame(2, $queue['rows'][0]['answers']);
        $this->assertTrue($queue['rows'][0]['has_risk']);

        $search = $this->actingAs($admin, 'admin')
            ->getJson(route('admin.reviews.data', ['q' => 'coin vault']))
            ->json();
        $this->assertSame(1, $search['meta']['total']);
        $this->assertSame('Coin Vault', $search['rows'][0]['title']);

        $all = $this->actingAs($admin, 'admin')
            ->getJson(route('admin.reviews.data', ['status' => 'all', 'sort' => 'reward']))
            ->json();
        $this->assertSame(3, $all['meta']['total']);

        $record = $this->actingAs($admin, 'admin')
            ->getJson(route('admin.reviews.show', $pending->id))
            ->assertOk()
            ->json('record');
        $this->assertTrue($record['can_decide']);
        $this->assertCount(2, $record['answers']);
        $this->assertTrue($record['answers'][0]['risk']);
        $this->assertSame(['Review', 'Reviewer', 'Risk signals'], array_slice(array_column($record['sections'], 'title'), 0, 3));
        $this->assertArrayHasKey('attention_check_failed', $record['reason_codes']);

        $decidedRecord = $this->actingAs($admin, 'admin')
            ->getJson(route('admin.reviews.show', $decided->id))
            ->json('record');
        $this->assertFalse($decidedRecord['can_decide']);
        $this->assertContains('Decision history', array_column($decidedRecord['sections'], 'title'));
    }

    public function test_approving_a_review_credits_the_review_wallet_and_notifies_the_reviewer(): void
    {
        $reviewer = $this->user('Frank Reviewer', 'frank');
        $submission = $this->reviewSubmission('Piggy Bank', $reviewer, 'pending_review');
        $admin = $this->admin('moderator');

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.reviews.decide', $submission->id), ['decision' => 'approved'])
            ->assertOk()
            ->assertJsonPath('record.status', 'approved');

        $this->assertSame('approved', $submission->refresh()->status->value);
        $this->assertSame('completed', $submission->task->refresh()->status->value);
        $this->assertSame(1, LedgerEntry::query()->where('entry_type', 'review_reward')->count());

        $notification = Notification::query()->where('user_id', $reviewer->id)->where('type', 'review_decision')->firstOrFail();
        $this->assertSame('Review approved: Piggy Bank', $notification->title);
        $this->assertDatabaseHas('audit_logs', ['action' => 'review_submission.approved']);
        $this->assertDatabaseHas('moderation_decisions', ['review_submission_id' => $submission->id, 'decision' => 'approved']);
    }

    public function test_rejecting_a_review_requires_a_reason_and_notifies_the_reviewer(): void
    {
        $reviewer = $this->user('Grace Reviewer', 'grace');
        $submission = $this->reviewSubmission('Piggy Bank', $reviewer, 'pending_review');
        $admin = $this->admin('moderator');

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.reviews.decide', $submission->id), ['decision' => 'rejected', 'reason_code' => 'attention_check_failed'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('reason');

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.reviews.decide', $submission->id), [
                'decision' => 'rejected',
                'reason_code' => 'attention_check_failed',
                'reason' => 'The attention check answer was wrong.',
            ])
            ->assertOk()
            ->assertJsonPath('record.status', 'rejected');

        $this->assertSame('rejected', $submission->refresh()->status->value);
        $this->assertSame('cancelled', $submission->task->refresh()->status->value);
        $this->assertSame(0, LedgerEntry::query()->where('entry_type', 'review_reward')->count());

        $notification = Notification::query()->where('user_id', $reviewer->id)->where('type', 'review_decision')->firstOrFail();
        $this->assertStringContainsString('attention check answer was wrong', $notification->body);
        $this->assertSame('rejected', $notification->data['status']);
        $this->assertDatabaseHas('moderation_decisions', [
            'review_submission_id' => $submission->id,
            'decision' => 'rejected',
            'reason_code' => 'attention_check_failed',
        ]);

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.reviews.decide', $submission->id), ['decision' => 'approved'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'This review has already been decided.');
    }

    // -----------------------------------------------------------------------
    // Ad shares
    // -----------------------------------------------------------------------

    public function test_the_ad_share_queue_role_gate_lists_pending_shares_and_filters_channels(): void
    {
        $user = $this->user('Hana Sharer', 'hana');
        $this->shareEvent('Summer Promo', $user, 'pending_validation', ['channel' => 'twitter']);
        $this->shareEvent('Summer Promo', $user, 'validated', ['channel' => 'facebook']);
        $this->shareEvent('Winter Promo', $user, 'pending_validation', ['channel' => 'facebook']);

        foreach (['super_admin', 'admin', 'moderator'] as $role) {
            $this->actingAs($this->admin($role), 'admin')
                ->get(route('admin.ad-shares.index'))
                ->assertOk()
                ->assertSee('window.TL_MOD_QUEUE', false);
        }
        foreach (['finance', 'content_admin'] as $role) {
            $this->actingAs($this->admin($role), 'admin')->get(route('admin.ad-shares.index'))->assertForbidden();
        }

        $admin = $this->admin('moderator');
        $queue = $this->actingAs($admin, 'admin')->getJson(route('admin.ad-shares.data'))->assertOk()->json();

        $this->assertSame(2, $queue['meta']['total']);
        $this->assertSame(['all' => 3, 'pending_validation' => 2, 'validated' => 1, 'rejected' => 0], $queue['status_counts']);
        $this->assertSame(['facebook', 'twitter'], $queue['channels']);
        $this->assertSame(2, $queue['rows'][0]['risk_signals']);

        $filtered = $this->actingAs($admin, 'admin')
            ->getJson(route('admin.ad-shares.data', ['channel' => 'twitter']))
            ->json();
        $this->assertSame(1, $filtered['meta']['total']);
        $this->assertSame('Summer Promo', $filtered['rows'][0]['title']);

        $search = $this->actingAs($admin, 'admin')
            ->getJson(route('admin.ad-shares.data', ['q' => 'winter']))
            ->json();
        $this->assertSame(1, $search['meta']['total']);
        $this->assertSame('Winter Promo', $search['rows'][0]['title']);
    }

    public function test_the_ad_share_record_exposes_evidence_risk_signals_and_history(): void
    {
        $user = $this->user('Ivy Sharer', 'ivy');
        $event = $this->shareEvent('Spring Promo', $user, 'pending_validation', [
            'channel' => 'instagram',
            'evidence' => ['screenshot_path' => 'shares/shot.jpg', 'shared_url' => 'https://social.test/p/1'],
        ]);

        $record = $this->actingAs($this->admin('moderator'), 'admin')
            ->getJson(route('admin.ad-shares.show', $event->id))
            ->assertOk()
            ->json('record');

        $this->assertTrue($record['can_decide']);
        $this->assertSame('Spring Promo', $record['title']);
        $this->assertSame('Instagram', $record['facts'][0]['value']);
        $this->assertContains('Submitted evidence', array_column($record['sections'], 'title'));
        $this->assertContains('Risk signals', array_column($record['sections'], 'title'));
        $this->assertCount(1, $record['evidence']);
        $this->assertSame(route('admin.ad-shares.proof', $event->id), $record['evidence'][0]['url']);
        $this->assertSame(
            route('admin.ad-shares.proof', ['event' => $event->id, 'download' => 1]),
            $record['evidence'][0]['download_url']
        );
        $this->assertSame('image', $record['evidence'][0]['type']);
    }

    public function test_approving_a_share_credits_the_share_wallet_and_notifies_the_user(): void
    {
        $user = $this->user('Jack Sharer', 'jack');
        $event = $this->shareEvent('Autumn Promo', $user, 'pending_validation');
        $admin = $this->admin('moderator');

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.ad-shares.decide', $event->id), ['decision' => 'approved'])
            ->assertOk()
            ->assertJsonPath('record.status', 'validated');

        $this->assertSame('validated', $event->refresh()->status->value);
        $this->assertSame('completed', $event->task->refresh()->status->value);
        $this->assertSame('1', (string) $event->task->ad->refresh()->total_share);
        $this->assertSame(1, LedgerEntry::query()->where('entry_type', 'ad_share_reward')->count());

        $notification = Notification::query()->where('user_id', $user->id)->where('type', 'ad_share_decision')->firstOrFail();
        $this->assertSame('Ad share approved', $notification->title);
        $this->assertDatabaseHas('audit_logs', ['action' => 'ad_share.approved']);
    }

    public function test_rejecting_a_share_requires_a_reason_and_notifies_the_user(): void
    {
        $user = $this->user('Kara Sharer', 'kara');
        $event = $this->shareEvent('Winter Promo', $user, 'pending_validation');
        $admin = $this->admin('moderator');

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.ad-shares.decide', $event->id), ['decision' => 'rejected'])
            ->assertStatus(422);

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.ad-shares.decide', $event->id), [
                'decision' => 'rejected',
                'reason_code' => 'link_not_public',
                'reason' => 'The shared post is private.',
            ])
            ->assertOk()
            ->assertJsonPath('record.status', 'rejected');

        $this->assertSame('rejected', $event->refresh()->status->value);
        $this->assertSame('cancelled', $event->task->refresh()->status->value);
        $this->assertSame(0, LedgerEntry::query()->where('entry_type', 'ad_share_reward')->count());

        $notification = Notification::query()->where('user_id', $user->id)->where('type', 'ad_share_decision')->firstOrFail();
        $this->assertSame('Ad share not approved', $notification->title);
        $this->assertStringContainsString('private', $notification->body);
        $this->assertDatabaseHas('moderation_decisions', [
            'ad_share_event_id' => $event->id,
            'decision' => 'rejected',
            'reason_code' => 'link_not_public',
        ]);
    }

    public function test_the_queue_page_loads_the_proof_preview_instead_of_opening_a_new_window(): void
    {
        $html = (string) $this->actingAs($this->admin('moderator'), 'admin')
            ->get(route('admin.ad-shares.index'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('id="mqProof"', $html);
        $this->assertStringContainsString('>View proof</button>', $html);
        $this->assertStringContainsString('js/admin/proof-preview.js', $html);
        $this->assertStringNotContainsString('target="_blank" rel="noopener">Open proof', $html);
    }

    public function test_the_share_proof_route_serves_the_stored_screenshot_inline(): void
    {
        Storage::fake('local');
        $event = $this->shareEvent('Proof Promo', $this->user(), 'pending_validation', [
            'evidence' => ['screenshot_path' => 'shares/proof.jpg'],
        ]);
        Storage::disk('local')->put('shares/proof.jpg', 'jpg-bytes');

        $inline = $this->actingAs($this->admin('moderator'), 'admin')
            ->get(route('admin.ad-shares.proof', $event->id))
            ->assertOk();
        $this->assertStringStartsWith('inline', (string) $inline->headers->get('content-disposition'));

        $attachment = $this->actingAs($this->admin('moderator'), 'admin')
            ->get(route('admin.ad-shares.proof', ['event' => $event->id, 'download' => 1]))
            ->assertOk();
        $this->assertStringStartsWith('attachment', (string) $attachment->headers->get('content-disposition'));

        $this->actingAs($this->admin('moderator'), 'admin')
            ->get(route('admin.ad-shares.proof', $this->shareEvent('Empty Promo', $this->user(), 'pending_validation')->id))
            ->assertNotFound();
    }

    // -----------------------------------------------------------------------
    // Subscription groups
    // -----------------------------------------------------------------------

    public function test_the_groups_page_is_content_gated_and_the_overview_reports_plans_members_and_value(): void
    {
        $group = SubscriptionGroup::query()->create([
            'group_key' => 'starter',
            'name' => 'Starter',
            'description' => 'Entry-level packages',
            'sort_order' => 1,
            'is_active' => true,
        ]);
        $pro = SubscriptionGroup::query()->create([
            'group_key' => 'pro',
            'name' => 'Pro',
            'sort_order' => 2,
            'is_active' => false,
        ]);

        $monthly = $this->plan($group, 'starter-monthly', 250000, 'monthly');
        $weekly = $this->plan($group, 'starter-weekly', 75000, 'weekly');
        $this->plan($pro, 'pro-quarterly', 900000, 'quarterly');

        $member = $this->user('Lara Member', 'lara');
        $this->subscription($member, $monthly);
        $other = $this->user('Miles Member', 'miles');
        $this->subscription($other, $weekly);

        foreach (['super_admin', 'admin', 'content_admin'] as $role) {
            $this->actingAs($this->admin($role), 'admin')
                ->get(route('admin.subscription-groups.index'))
                ->assertOk()
                ->assertSee('window.TL_GROUPS', false)
                ->assertSee('sg-grid', false);
        }
        $this->actingAs($this->admin('moderator'), 'admin')
            ->get(route('admin.subscription-groups.index'))
            ->assertForbidden();

        $admin = $this->admin('content_admin');
        $payload = $this->actingAs($admin, 'admin')
            ->getJson(route('admin.subscription-groups.data'))
            ->assertOk()
            ->json();

        $this->assertSame(2, $payload['meta']['total']);
        $this->assertFalse($payload['meta']['paginated']);
        $this->assertSame(['all' => 2, 'active' => 1, 'inactive' => 1], $payload['status_counts']);
        $this->assertSame(['groups', 'plans', 'members', 'value'], array_column($payload['stats'], 'key'));

        $starter = collect($payload['rows'])->firstWhere('group_key', 'starter');
        $this->assertSame(2, $starter['plans_count']);
        $this->assertSame(2, $starter['active_plans']);
        $this->assertSame(2, $starter['members']);
        $this->assertSame('750.00 – 2,500.00 NGN', $starter['price_range']);
        // 2,500 monthly + 750 weekly normalised to 3,250/month.
        $this->assertSame('5,750.00 NGN', $starter['monthly_value']);
        $this->assertSame(2, count($starter['plans']));

        $inactive = $this->actingAs($admin, 'admin')
            ->getJson(route('admin.subscription-groups.data', ['status' => 'inactive']))
            ->json();
        $this->assertSame(1, $inactive['meta']['total']);
        $this->assertSame('Pro', $inactive['rows'][0]['name']);
        $this->assertSame('9,000.00 NGN', $inactive['rows'][0]['price_range']);

        $searched = $this->actingAs($admin, 'admin')
            ->getJson(route('admin.subscription-groups.data', ['q' => 'entry-level']))
            ->json();
        $this->assertSame(1, $searched['meta']['total']);
        $this->assertSame('Starter', $searched['rows'][0]['name']);

        $ordered = $this->actingAs($admin, 'admin')
            ->getJson(route('admin.subscription-groups.data', ['sort' => 'members']))
            ->json();
        $this->assertSame(['Starter', 'Pro'], array_column($ordered['rows'], 'name'));
    }

    public function test_a_group_can_be_created_updated_toggled_and_deleted(): void
    {
        $admin = $this->admin('content_admin');

        $created = $this->actingAs($admin, 'admin')
            ->postJson(route('admin.subscription-groups.store'), [
                'group_key' => 'VIP',
                'name' => 'VIP',
                'description' => 'Top tier',
                'sort_order' => 3,
            ])
            ->assertStatus(201)
            ->assertJsonPath('record.group_key', 'vip')
            ->assertJsonPath('record.status', 'active')
            ->json();

        $id = $created['record']['id'];
        $this->assertDatabaseHas('subscription_groups', ['group_key' => 'vip', 'name' => 'VIP', 'sort_order' => 3]);

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.subscription-groups.store'), ['group_key' => 'vip', 'name' => 'Duplicate'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('group_key');

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.subscription-groups.store'), ['group_key' => 'Bad Key', 'name' => ''])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['group_key', 'name']);

        $this->actingAs($admin, 'admin')
            ->patchJson(route('admin.subscription-groups.update', $id), [
                'group_key' => 'vip',
                'name' => 'VIP Elite',
                'sort_order' => 4,
                'is_active' => false,
            ])
            ->assertOk()
            ->assertJsonPath('record.name', 'VIP Elite')
            ->assertJsonPath('record.status', 'inactive');

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.subscription-groups.toggle', $id))
            ->assertOk()
            ->assertJsonPath('record.status', 'active');

        $this->actingAs($admin, 'admin')
            ->deleteJson(route('admin.subscription-groups.destroy', $id))
            ->assertOk();

        $this->assertDatabaseMissing('subscription_groups', ['id' => $id]);

        $this->actingAs($this->admin('moderator'), 'admin')
            ->postJson(route('admin.subscription-groups.store'), ['group_key' => 'nope', 'name' => 'Nope'])
            ->assertForbidden();
    }

    public function test_a_group_that_still_has_plans_cannot_be_deleted(): void
    {
        $admin = $this->admin('content_admin');
        $group = SubscriptionGroup::query()->create([
            'group_key' => 'busy',
            'name' => 'Busy',
            'sort_order' => 0,
            'is_active' => true,
        ]);
        $this->plan($group, 'busy-plan', 100000, 'monthly');

        $this->actingAs($admin, 'admin')
            ->deleteJson(route('admin.subscription-groups.destroy', $group->id))
            ->assertStatus(409)
            ->assertJsonPath('message', 'This group still has 1 plan(s). Move them to another group or deactivate it instead.');

        $this->assertDatabaseHas('subscription_groups', ['id' => $group->id]);
    }

    // -----------------------------------------------------------------------
    // Builders
    // -----------------------------------------------------------------------

    private function admin(string $role): Admin
    {
        return Admin::query()->create([
            'full_name' => ucfirst(str_replace('_', ' ', $role)).' Admin',
            'email' => $role.'-'.Str::lower(Str::random(6)).'@tlstore.test',
            'password' => 'StrongPassword!2345',
            'role' => $role,
            'status' => 'active',
        ]);
    }

    private function user(string $name = 'Queue Tester', ?string $username = null): User
    {
        static $counter = 0;
        $counter++;

        return User::query()->create([
            'full_name' => $name,
            'username' => $username ?? 'queue-tester-'.$counter,
            'email' => 'queue-tester-'.$counter.'@example.test',
            'country_code' => 'NG',
            'preferred_currency' => 'NGN',
            'wallet_currency' => 'NGN',
            'role' => 'reviewer',
            'status' => 'active',
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function deposit(User $user, array $overrides = []): ManualDepositSubmission
    {
        static $counter = 0;
        $counter++;

        $currency = (string) ($overrides['currency'] ?? 'NGN');
        $amount = (int) ($overrides['amount_minor'] ?? 300000);

        $intent = PaymentIntent::query()->create([
            'user_id' => $user->id,
            'purpose' => 'topup',
            'amount_minor' => $amount,
            'currency' => $currency,
            'provider' => 'manual',
            'idempotency_key' => 'deposit-'.$counter.'-'.Str::lower(Str::random(6)),
            'status' => 'pending',
        ]);

        $deposit = ManualDepositSubmission::query()->create(array_merge([
            'payment_intent_id' => $intent->id,
            'user_id' => $user->id,
            'amount_minor' => $amount,
            'currency' => $currency,
            'bank_reference' => 'BANK-'.$counter,
            'status' => 'submitted',
            'submitted_at' => now()->subHours($counter),
        ], $overrides));

        // The submitted_at override above is applied after create() only when set.
        return $deposit->refresh();
    }

    private function app(string $name): StoreApp
    {
        return StoreApp::query()->create([
            'name' => $name,
            'short_code' => Str::lower(Str::slug($name, '_')).'_'.Str::lower(Str::random(3)),
            'store' => 'Google Play',
            'brand_color' => '#0a8659',
            'developer' => $name.' Labs',
            'category' => 'Finance',
            'description' => 'A listing used by the moderation tests.',
            'status' => 'active',
            'currency' => 'NGN',
            'review_reward' => 0,
            'maximum_review' => 0,
        ]);
    }

    /**
     * A published questionnaire with one risky question and one attention check.
     */
    private function publishedVersion(): ReviewTemplateVersion
    {
        static $counter = 0;
        $counter++;

        $template = ReviewTemplate::query()->create([
            'template_key' => 'moderation_'.$counter,
            'name' => 'Moderation Review',
            'status' => 'published',
        ]);

        $version = ReviewTemplateVersion::query()->create([
            'review_template_id' => $template->id,
            'version' => $counter,
            'status' => 'published',
            'published_at' => now(),
        ]);

        $risk = ReviewQuestion::query()->create([
            'question_key' => 'risk_'.$counter,
            'step_name' => 'First look',
            'step_order' => 1,
            'question_order' => 1,
            'prompt' => 'Do the screenshots match the app?',
            'type' => 'single_choice',
            'options' => ['Yes, they match', 'Not really'],
            'settings' => ['risk_option_indexes' => [1]],
        ]);

        $attention = ReviewQuestion::query()->create([
            'question_key' => 'attention_'.$counter,
            'step_name' => 'First look',
            'step_order' => 1,
            'question_order' => 2,
            'prompt' => 'Quality check: select “Somewhat”.',
            'type' => 'single_choice',
            'options' => ['Not at all', 'Somewhat', 'Very much'],
            'is_attention_check' => true,
            'attention_check_answer' => json_encode('Somewhat'),
        ]);

        foreach ([$risk, $attention] as $position => $question) {
            \Illuminate\Support\Facades\DB::table('review_template_version_questions')->insert([
                'review_template_version_id' => $version->id,
                'review_question_id' => $question->id,
                'step_order' => 1,
                'step_name' => 'First look',
                'question_order' => $position + 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $version;
    }

    private function reviewSubmission(string $appName, User $reviewer, string $status, ?string $decision = null): ReviewSubmission
    {
        static $counter = 0;
        $counter++;

        $version = $this->publishedVersion();
        $app = $this->app($appName);

        $campaign = AppReviewCampaign::query()->create([
            'campaign_key' => 'moderation-campaign-'.$counter,
            'app_id' => $app->id,
            'owner_id' => null,
            'paid_amount_minor' => 250000,
            'currency' => 'NGN',
            'location' => 'NG',
            'review_reward_minor' => 25000,
            'maximum_review' => 10,
            'completed_reviews' => 0,
            'reserved_reviews' => 1,
            'status' => 'active',
            'review_template_version_id' => $version->id,
        ]);

        $task = ReviewTask::query()->create([
            'app_review_campaign_id' => $campaign->id,
            'reviewer_id' => $reviewer->id,
            'review_template_version_id' => $version->id,
            'status' => $decision === null ? 'submitted' : ($decision === 'approved' ? 'completed' : 'cancelled'),
            'idempotency_key' => 'review-'.$counter.'-'.Str::lower(Str::random(6)),
            'reserved_reward_minor' => 25000,
            'reward_currency' => 'NGN',
            'claimed_at' => now()->subHours(6),
        ]);

        $submission = ReviewSubmission::query()->create([
            'review_task_id' => $task->id,
            'reviewer_id' => $reviewer->id,
            'review_template_version_id' => $version->id,
            'status' => $status,
            'duration_seconds' => 420,
            'submitted_at' => now()->subHours(4),
            'decided_at' => $decision === null ? null : now(),
        ]);

        $questions = ReviewQuestion::query()->whereIn('question_key', ['risk_'.$version->version, 'attention_'.$version->version])->get()->keyBy('question_key');
        ReviewAnswer::query()->create([
            'review_submission_id' => $submission->id,
            'review_question_id' => $questions['risk_'.$version->version]->id,
            'answer_value' => ['value' => 'Not really'],
        ]);
        ReviewAnswer::query()->create([
            'review_submission_id' => $submission->id,
            'review_question_id' => $questions['attention_'.$version->version]->id,
            'answer_value' => ['value' => 'Not at all'],
        ]);

        RiskSignal::query()->create([
            'signal_key' => 'risk-signal-'.$counter,
            'review_submission_id' => $submission->id,
            'signal_type' => 'attention_check',
            'severity' => 'high',
            'source' => 'rule',
            'created_at' => now(),
        ]);

        if ($decision !== null) {
            ModerationDecision::query()->create([
                'decision_key' => 'review-'.$submission->id.'-'.Str::lower(Str::random(6)),
                'review_submission_id' => $submission->id,
                'decision' => $decision,
                'reason_code' => $decision === 'rejected' ? 'attention_check_failed' : 'quality_pass',
                'reason' => $decision === 'rejected' ? 'Reject notes' : 'Approved notes',
                'decided_at' => now(),
            ]);
        }

        return $submission;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function shareEvent(string $adTitle, User $user, string $status, array $overrides = []): AdShareEvent
    {
        static $counter = 0;
        $counter++;

        $ad = Ad::query()->create([
            'campaign_key' => 'ad-'.$counter,
            'title' => $adTitle,
            'type' => 'others',
            'description' => 'Share this promo.',
            'paid_amount' => 5000,
            'currency' => 'NGN',
            'total_share' => 0,
            'reserved_share' => 1,
            'share_reward' => 500,
            'maximum_share' => 20,
            'status' => 'active',
            'featured' => 0,
        ]);

        $task = AdShareTask::query()->create([
            'ad_id' => $ad->id,
            'user_id' => $user->id,
            'status' => $status === 'pending_validation' ? 'reserved' : ($status === 'validated' ? 'completed' : 'cancelled'),
            'idempotency_key' => 'share-'.$counter.'-'.Str::lower(Str::random(6)),
            'reserved_reward_minor' => 50000,
            'claimed_at' => now()->subHours(3),
        ]);

        $event = AdShareEvent::query()->create(array_merge([
            'ad_share_task_id' => $task->id,
            'channel' => 'twitter',
            'tracking_token' => 'track-'.$counter.'-'.Str::lower(Str::random(8)),
            'external_reference' => 'SR-'.$counter,
            'status' => $status,
            'verification_method' => 'manual',
            'evidence' => ['screenshot_path' => 'shares/shot-'.$counter.'.jpg'],
            'shared_at' => now()->subHours(2),
        ], $overrides));

        RiskSignal::query()->create([
            'signal_key' => 'share-signal-'.$counter.'-a',
            'ad_share_event_id' => $event->id,
            'signal_type' => 'link_mismatch',
            'severity' => 'medium',
            'source' => 'rule',
            'created_at' => now(),
        ]);
        RiskSignal::query()->create([
            'signal_key' => 'share-signal-'.$counter.'-b',
            'ad_share_event_id' => $event->id,
            'signal_type' => 'new_account',
            'severity' => 'low',
            'source' => 'rule',
            'created_at' => now(),
        ]);

        return $event;
    }

    private function plan(SubscriptionGroup $group, string $key, int $priceMinor, string $interval): SubscriptionPlan
    {
        return SubscriptionPlan::query()->create([
            'plan_key' => $key,
            'subscription_group_id' => $group->id,
            'product_type' => 'marketplace_access',
            'name' => Str::headline(str_replace('-', ' ', $key)),
            'billing_interval' => $interval,
            'duration_count' => 1,
            'price_minor' => $priceMinor,
            'currency' => 'NGN',
            'discount' => 0,
            'bonus' => 0,
            'is_special' => 0,
            'addons' => false,
            'is_active' => true,
            'features' => [],
        ]);
    }

    private function subscription(User $user, SubscriptionPlan $plan): UserSubscription
    {
        return UserSubscription::query()->create([
            'user_id' => $user->id,
            'subscription_plan_id' => $plan->id,
            'product_type' => 'marketplace_access',
            'status' => 'active',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addMonth(),
            'plan_snapshot' => ['plan_id' => $plan->id, 'price_minor' => $plan->price_minor],
        ]);
    }
}
