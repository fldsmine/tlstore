<?php

namespace Tests\Feature;

use App\Enums\SponsoredTaskStatus;
use App\Enums\SponsoredTaskType;
use App\Models\Admin;
use App\Models\ExchangeRateSnapshot;
use App\Models\LedgerEntry;
use App\Models\SponsoredTask;
use App\Models\SponsoredTaskSubmission;
use App\Models\SystemSetting;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Sponsored tasks: the platform-run share task any registered member can do.
 *
 * Four rules are pinned here because they are the whole feature:
 *   1. only today's live tasks that the member has not done are listed;
 *   2. the feature switch empties the feed and refuses the actions;
 *   3. a proof is approved only with an uploaded image *and* enough tracked
 *      time on the task page;
 *   4. an approval pays the bonus wallet in the member's wallet currency.
 */
class SponsoredTasksTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Proofs are private evidence: the upload names the `local` disk, and
        // the console streams them from there. Nothing about a proof is public.
        Storage::fake('local');

        // users.country_code is a foreign key to countries.code.
        \App\Models\Country::query()->firstOrCreate(['code' => 'NG'], [
            'name' => 'Nigeria',
            'default_currency' => 'NGN',
            'is_available' => true,
        ]);

        // USD -> NGN so the reward can be converted into a Nigerian wallet.
        ExchangeRateSnapshot::query()->create([
            'base_currency' => 'USD',
            'quote_currency' => 'NGN',
            'rate' => 1500,
            'source' => 'test',
            'is_fallback' => false,
            'fetched_at' => now(),
        ]);
    }

    public function test_the_feed_lists_only_todays_live_tasks_the_member_has_not_done(): void
    {
        $user = $this->user();

        $today = $this->task(['title' => 'Today move']);
        $this->task(['title' => 'Yesterday move', 'publish_date' => now()->subDay()->toDateString()]);
        $this->task(['title' => 'Draft move', 'status' => SponsoredTaskStatus::Draft->value]);
        $this->task(['title' => 'Paused move', 'status' => SponsoredTaskStatus::Paused->value]);
        $done = $this->task(['title' => 'Already done']);

        SponsoredTaskSubmission::query()->create([
            'sponsored_task_id' => $done->id,
            'user_id' => $user->id,
            'status' => SponsoredTaskSubmission::STATUS_PENDING,
            'opened_at' => now()->subMinutes(10),
            'proof_uploaded_at' => now()->subMinutes(9),
            'proof_path' => 'sponsored-task-proofs/'.$user->id.'/proof.jpg',
            'spent_seconds' => 600,
            'reward_minor' => 200,
            'reward_currency' => 'USD',
        ]);

        $this->withToken($this->token($user))
            ->getJson('/api/v1/sponsored-tasks')
            ->assertOk()
            ->assertJsonPath('enabled', true)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $today->id)
            ->assertJsonPath('data.0.title', 'Today move')
            ->assertJsonPath('data.0.task_type', 'facebook')
            ->assertJsonPath('data.0.reward_minor', 200);
    }

    public function test_the_feed_keeps_a_task_the_member_opened_but_never_finished(): void
    {
        $user = $this->user();

        $opened = $this->task(['title' => 'Opened, never finished']);
        $submitted = $this->task(['title' => 'Proof submitted']);
        $untouched = $this->task(['title' => 'Untouched']);

        // Opened and walked away: no proof, so the card must stay.
        SponsoredTaskSubmission::query()->create([
            'sponsored_task_id' => $opened->id,
            'user_id' => $user->id,
            'status' => SponsoredTaskSubmission::STATUS_OPENED,
            'opened_at' => now()->subMinutes(30),
            'reward_minor' => $opened->rewardMinor(),
            'reward_currency' => $opened->currency,
        ]);

        // Proof uploaded: this one is done and leaves the strip.
        SponsoredTaskSubmission::query()->create([
            'sponsored_task_id' => $submitted->id,
            'user_id' => $user->id,
            'status' => SponsoredTaskSubmission::STATUS_PENDING,
            'opened_at' => now()->subMinutes(20),
            'proof_uploaded_at' => now()->subMinutes(19),
            'spent_seconds' => 600,
            'proof_path' => 'sponsored-task-proofs/'.$user->id.'/proof.jpg',
            'reward_minor' => $submitted->rewardMinor(),
            'reward_currency' => $submitted->currency,
        ]);

        $titles = collect($this->withToken($this->token($user))
            ->getJson('/api/v1/sponsored-tasks')
            ->assertOk()
            ->json('data'))->pluck('title')->all();

        $this->assertEqualsCanonicalizing(
            ['Opened, never finished', 'Untouched'],
            $titles,
            'Only an uploaded proof takes a task off the dashboard.'
        );

        // And the task page offers it back instead of turning the member away.
        $this->withToken($this->token($user))
            ->getJson('/api/v1/sponsored-tasks/'.$opened->id)
            ->assertOk()
            ->assertJsonPath('data.available', true)
            ->assertJsonPath('data.can_submit_proof', true)
            ->assertJsonPath('data.submission.status', SponsoredTaskSubmission::STATUS_OPENED);

        // Reopening keeps the first timestamp, so the time-on-task rule cannot
        // be reset by closing the page and coming back.
        $original = SponsoredTaskSubmission::query()
            ->where('sponsored_task_id', $opened->id)
            ->firstOrFail()
            ->opened_at;

        $this->withToken($this->token($user))
            ->postJson('/api/v1/sponsored-tasks/'.$opened->id.'/open')
            ->assertOk()
            ->assertJsonPath('data.status', SponsoredTaskSubmission::STATUS_OPENED);

        $this->assertSame(
            1,
            SponsoredTaskSubmission::query()->where('sponsored_task_id', $opened->id)->count(),
        );
        $this->assertEquals(
            $original,
            SponsoredTaskSubmission::query()
                ->where('sponsored_task_id', $opened->id)
                ->firstOrFail()
                ->opened_at,
        );
    }

    public function test_the_feed_is_empty_and_the_actions_refuse_when_the_feature_is_off(): void
    {
        $user = $this->user();
        $task = $this->task();

        SystemSetting::query()->updateOrCreate(
            ['setting_key' => 'sponsored_tasks.enabled'],
            ['value' => false, 'is_public' => true],
        );

        $this->withToken($this->token($user))
            ->getJson('/api/v1/sponsored-tasks')
            ->assertOk()
            ->assertJsonPath('enabled', false)
            ->assertJsonCount(0, 'data');

        $this->withToken($this->token($user))
            ->postJson('/api/v1/sponsored-tasks/'.$task->id.'/open')
            ->assertStatus(422);

        $this->assertSame(0, SponsoredTaskSubmission::query()->count());
    }

    public function test_a_member_without_a_subscription_can_open_and_submit_proof(): void
    {
        $user = $this->user();
        $task = $this->task();

        // No subscription, no package: nothing about this feature needs one.
        $this->assertSame(0, $user->subscriptions()->count());

        $open = $this->withToken($this->token($user))
            ->postJson('/api/v1/sponsored-tasks/'.$task->id.'/open')
            ->assertCreated()
            ->assertJsonPath('data.status', SponsoredTaskSubmission::STATUS_OPENED);

        $submissionId = (int) $open->json('data.submission_id');
        $this->assertNotNull(
            SponsoredTaskSubmission::query()->find($submissionId)?->opened_at,
            'Opening the task must stamp the server-side start time.'
        );

        $this->withToken($this->token($user))
            ->post('/api/v1/sponsored-tasks/'.$task->id.'/submit', [
                'proof' => UploadedFile::fake()->image('proof.jpg', 600, 600),
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', SponsoredTaskSubmission::STATUS_PENDING);

        $submission = SponsoredTaskSubmission::query()->findOrFail($submissionId);
        $this->assertSame(SponsoredTaskSubmission::STATUS_PENDING, $submission->status);
        $this->assertNotNull($submission->proof_uploaded_at);
        $this->assertStringStartsWith('sponsored-task-proofs/'.$user->id.'/', (string) $submission->proof_path);
        Storage::disk('local')->assertExists((string) $submission->proof_path);

        // The queued reward shows up in the member's activity as pending.
        $transaction = Transaction::query()
            ->where('reference', 'sponsored-task-submission:'.$submission->id)
            ->firstOrFail();
        $this->assertSame('sponsored_task', $transaction->type->value);
        $this->assertSame('pending', $transaction->status);

        // The task can only be done once.
        $this->withToken($this->token($user))
            ->postJson('/api/v1/sponsored-tasks/'.$task->id.'/open')
            ->assertStatus(422);
    }

    public function test_a_proof_needs_an_image(): void
    {
        $user = $this->user();
        $task = $this->task();

        $this->withToken($this->token($user))
            ->postJson('/api/v1/sponsored-tasks/'.$task->id.'/submit', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors('proof');
    }

    public function test_the_history_lists_every_submission_with_its_outcome(): void
    {
        $user = $this->user();
        $other = $this->user();

        // Decided, pending, and opened-but-never-finished: the three states the
        // history page has to tell apart.
        $approved = $this->task(['title' => 'Approved move']);
        SponsoredTaskSubmission::query()->create([
            'sponsored_task_id' => $approved->id,
            'user_id' => $user->id,
            'status' => SponsoredTaskSubmission::STATUS_APPROVED,
            'opened_at' => now()->subHours(3),
            'proof_uploaded_at' => now()->subHours(3)->addMinutes(6),
            'spent_seconds' => 360,
            'proof_path' => 'sponsored-task-proofs/'.$user->id.'/approved.jpg',
            'reward_minor' => 200,
            'reward_currency' => 'USD',
            'awarded_minor' => 300000,
            'awarded_currency' => 'NGN',
            'decision_code' => 'app_auto_approved',
            'decided_at' => now()->subHours(2),
        ]);

        $rejected = $this->task(['title' => 'Rejected move']);
        SponsoredTaskSubmission::query()->create([
            'sponsored_task_id' => $rejected->id,
            'user_id' => $user->id,
            'status' => SponsoredTaskSubmission::STATUS_REJECTED,
            'opened_at' => now()->subHours(2),
            'proof_uploaded_at' => now()->subHours(2)->addSeconds(40),
            'spent_seconds' => 40,
            'proof_path' => 'sponsored-task-proofs/'.$user->id.'/rejected.jpg',
            'reward_minor' => 200,
            'reward_currency' => 'USD',
            'decision_code' => 'insufficient_time',
            'decision_reason' => 'The proof was uploaded too soon after opening the task.',
            'decided_at' => now()->subHour(),
        ]);

        $awaiting = $this->task([
            'title' => 'Awaiting proof',
            'share_image' => 'sponsored-tasks/poster.jpg',
        ]);
        SponsoredTaskSubmission::query()->create([
            'sponsored_task_id' => $awaiting->id,
            'user_id' => $user->id,
            'status' => SponsoredTaskSubmission::STATUS_OPENED,
            'opened_at' => now()->subMinutes(20),
            'reward_minor' => 200,
            'reward_currency' => 'USD',
        ]);

        // Another member's work must never appear in this history.
        SponsoredTaskSubmission::query()->create([
            'sponsored_task_id' => $this->task(['title' => 'Someone else'])->id,
            'user_id' => $other->id,
            'status' => SponsoredTaskSubmission::STATUS_PENDING,
            'opened_at' => now()->subMinutes(5),
            'proof_uploaded_at' => now()->subMinutes(4),
            'spent_seconds' => 60,
            'proof_path' => 'sponsored-task-proofs/'.$other->id.'/proof.jpg',
            'reward_minor' => 200,
            'reward_currency' => 'USD',
        ]);

        $response = $this->withToken($this->token($user))
            ->getJson('/api/v1/me/sponsored-task-submissions')
            ->assertOk()
            ->assertJsonPath('enabled', true)
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('meta.counts.awaiting_proof', 1)
            ->assertJsonPath('meta.counts.pending', 0)
            ->assertJsonPath('meta.counts.approved', 1)
            ->assertJsonPath('meta.counts.rejected', 1)
            ->assertJsonPath('meta.counts.total', 3);

        // Newest first: the task that still owes a proof is at the top, with the
        // form reopened for it.
        $response
            ->assertJsonPath('data.0.task.title', 'Awaiting proof')
            ->assertJsonPath('data.0.status', SponsoredTaskSubmission::STATUS_OPENED)
            ->assertJsonPath('data.0.status_label', 'Opened')
            ->assertJsonPath('data.0.status_tone', 'muted')
            ->assertJsonPath('data.0.can_submit_proof', true)
            ->assertJsonPath('data.0.proof_uploaded_at', null)
            ->assertJsonPath('data.0.reward_label', '2.00 USD')
            ->assertJsonPath('data.0.spent_label', '—');

        $this->assertStringContainsString(
            'storage/sponsored-tasks/poster.jpg',
            (string) $response->json('data.0.task.share_image'),
        );

        // The rejection carries the code, the reason and no money.
        $response
            ->assertJsonPath('data.1.status', SponsoredTaskSubmission::STATUS_REJECTED)
            ->assertJsonPath('data.1.status_label', 'Rejected')
            ->assertJsonPath('data.1.status_tone', 'red')
            ->assertJsonPath('data.1.can_submit_proof', false)
            ->assertJsonPath('data.1.decision_code', 'insufficient_time')
            ->assertJsonPath('data.1.decision_reason', 'The proof was uploaded too soon after opening the task.')
            ->assertJsonPath('data.1.awarded_label', '—')
            ->assertJsonPath('data.1.spent_label', '40s');

        // The approval shows what the bonus wallet actually received.
        $response
            ->assertJsonPath('data.2.status', SponsoredTaskSubmission::STATUS_APPROVED)
            ->assertJsonPath('data.2.status_tone', 'green')
            ->assertJsonPath('data.2.awarded_label', '3,000.00 NGN')
            ->assertJsonPath('data.2.spent_label', '6m 0s')
            ->assertJsonPath('data.2.decision_code', 'app_auto_approved');
    }

    public function test_a_late_proof_is_offered_only_while_the_task_is_still_open(): void
    {
        $user = $this->user();

        $today = $this->task(['title' => 'Finish me']);
        $missed = $this->task([
            'title' => 'Missed yesterday',
            'publish_date' => now()->subDay()->toDateString(),
        ]);

        $resumable = SponsoredTaskSubmission::query()->create([
            'sponsored_task_id' => $today->id,
            'user_id' => $user->id,
            'status' => SponsoredTaskSubmission::STATUS_OPENED,
            'opened_at' => now()->subMinutes(5),
            'reward_minor' => $today->rewardMinor(),
            'reward_currency' => $today->currency,
        ]);

        $closed = SponsoredTaskSubmission::query()->create([
            'sponsored_task_id' => $missed->id,
            'user_id' => $user->id,
            'status' => SponsoredTaskSubmission::STATUS_OPENED,
            'opened_at' => now()->subDay(),
            'reward_minor' => $missed->rewardMinor(),
            'reward_currency' => $missed->currency,
        ]);

        $rows = collect($this->withToken($this->token($user))
            ->getJson('/api/v1/me/sponsored-task-submissions')
            ->assertOk()
            ->json('data'))->keyBy('id');

        $this->assertTrue((bool) $rows[$resumable->id]['can_submit_proof']);
        $this->assertFalse((bool) $rows[$closed->id]['can_submit_proof']);

        // The task page gets the same answer, so it reopens the upload form
        // instead of claiming a proof was received.
        $this->withToken($this->token($user))
            ->getJson('/api/v1/sponsored-tasks/'.$today->id)
            ->assertOk()
            ->assertJsonPath('data.can_submit_proof', true)
            ->assertJsonPath('data.available', true)
            ->assertJsonPath('data.submission.status', SponsoredTaskSubmission::STATUS_OPENED);

        // The late proof fills in the row the member already had — it does not
        // create a second attempt.
        $this->withToken($this->token($user))
            ->post('/api/v1/sponsored-tasks/'.$today->id.'/submit', [
                'proof' => UploadedFile::fake()->image('proof.jpg', 600, 600),
            ])
            ->assertCreated()
            ->assertJsonPath('data.submission_id', $resumable->id)
            ->assertJsonPath('data.status', SponsoredTaskSubmission::STATUS_PENDING);

        // Yesterday's task is closed for good: the same upload is refused.
        $this->withToken($this->token($user))
            ->post('/api/v1/sponsored-tasks/'.$missed->id.'/submit', [
                'proof' => UploadedFile::fake()->image('proof.jpg', 600, 600),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('task');
    }

    public function test_the_auto_approver_pays_the_bonus_wallet_in_the_wallet_currency(): void
    {
        $user = $this->user(['wallet_currency' => 'NGN', 'preferred_currency' => 'NGN']);
        $task = $this->task(['task_reward' => 2, 'currency' => 'USD']);

        $submission = $this->pendingSubmission($user, $task, spentSeconds: 600, uploadedMinutesAgo: 60);

        $this->artisan('app:auto-approve-sponsored-tasks')
            ->assertExitCode(0);

        $submission->refresh();
        $this->assertSame(SponsoredTaskSubmission::STATUS_APPROVED, $submission->status);
        $this->assertSame('NGN', $submission->awarded_currency);
        // 2 USD at 1500 NGN per USD.
        $this->assertSame(300000, (int) $submission->awarded_minor);

        $wallet = Wallet::query()
            ->where('user_id', $user->id)
            ->where('wallet_type', 'bonus')
            ->where('currency', 'NGN')
            ->firstOrFail();

        $entry = LedgerEntry::query()
            ->where('idempotency_key', 'sponsored-task-reward-'.$submission->id)
            ->firstOrFail();

        $this->assertSame($wallet->id, $entry->wallet_id);
        $this->assertSame(300000, (int) $entry->amount_minor);
        $this->assertSame('USD', $entry->metadata['source_currency']);
        $this->assertSame('sponsored_task_reward', $entry->entry_type);

        $this->assertSame(1, (int) $task->refresh()->total_share);
        $this->assertSame(
            'approved',
            Transaction::query()->where('reference', 'sponsored-task-submission:'.$submission->id)->value('status')
        );
    }

    public function test_a_proof_uploaded_before_the_required_time_is_rejected(): void
    {
        $user = $this->user();
        $task = $this->task();

        $submission = $this->pendingSubmission($user, $task, spentSeconds: 5, uploadedMinutesAgo: 60);

        $this->artisan('app:auto-approve-sponsored-tasks')->assertExitCode(0);

        $submission->refresh();
        $this->assertSame(SponsoredTaskSubmission::STATUS_REJECTED, $submission->status);
        $this->assertSame('insufficient_time', $submission->decision_code);

        $this->assertSame(0, LedgerEntry::query()->where('source_type', 'sponsored_task_submission')->count());
        $this->assertSame(0, (int) $task->refresh()->total_share);
    }

    public function test_a_proof_without_an_image_is_rejected(): void
    {
        $user = $this->user();
        $task = $this->task();

        $submission = $this->pendingSubmission($user, $task, spentSeconds: 900, uploadedMinutesAgo: 60);
        $submission->update(['proof_path' => null]);

        $this->artisan('app:auto-approve-sponsored-tasks')->assertExitCode(0);

        $submission->refresh();
        $this->assertSame(SponsoredTaskSubmission::STATUS_REJECTED, $submission->status);
        $this->assertSame('missing_proof', $submission->decision_code);
    }

    public function test_the_approver_waits_for_the_configured_delay(): void
    {
        $user = $this->user();
        $task = $this->task();
        $submission = $this->pendingSubmission($user, $task, spentSeconds: 600, uploadedMinutesAgo: 2);

        SystemSetting::query()->updateOrCreate(
            ['setting_key' => 'app.auto_approve_sponsor_task.delay_minutes'],
            ['value' => 30, 'is_public' => false],
        );

        $this->artisan('app:auto-approve-sponsored-tasks')->assertExitCode(0);
        $this->assertSame(
            SponsoredTaskSubmission::STATUS_PENDING,
            $submission->refresh()->status,
            'A proof inside the wait window must stay pending.'
        );

        // Past the window it is decided.
        $submission->update(['proof_uploaded_at' => now()->subMinutes(31)]);

        $this->artisan('app:auto-approve-sponsored-tasks')->assertExitCode(0);
        $this->assertSame(SponsoredTaskSubmission::STATUS_APPROVED, $submission->refresh()->status);
    }

    public function test_a_delay_of_zero_switches_the_approver_off(): void
    {
        $user = $this->user();
        $task = $this->task();
        $submission = $this->pendingSubmission($user, $task, spentSeconds: 600, uploadedMinutesAgo: 120);

        SystemSetting::query()->updateOrCreate(
            ['setting_key' => 'app.auto_approve_sponsor_task.delay_minutes'],
            ['value' => 0, 'is_public' => false],
        );

        $this->artisan('app:auto-approve-sponsored-tasks')->assertExitCode(0);

        $this->assertSame(SponsoredTaskSubmission::STATUS_PENDING, $submission->refresh()->status);
    }

    public function test_the_admin_console_lists_creates_and_switches_status(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin, 'admin')
            ->get(route('admin.console.index', 'sponsored-tasks'))
            ->assertOk()
            ->assertSee('window.TL_CONSOLE', false);

        $create = $this->actingAs($admin, 'admin')
            ->postJson(route('admin.console.store', 'sponsored-tasks'), [
                'title' => 'Facebook group post',
                'task_type' => SponsoredTaskType::Facebook->value,
                'instruction' => 'Copy the message, download the image and post it in a group.',
                'share_message' => 'Join TL Store and start earning today.',
                'task_url' => 'https://tlstore.org/register',
                'task_reward' => '20.00',
                'currency' => 'NGN',
                'publish_date' => now()->toDateString(),
                'status' => SponsoredTaskStatus::Draft->value,
            ])
            ->assertCreated()
            ->assertJsonPath('row.badge.label', 'Draft')
            ->assertJsonPath('row.status.value', 'draft');

        $id = (int) $create->json('row.id');
        $task = SponsoredTask::query()->findOrFail($id);
        $this->assertSame('Facebook group post', $task->title);
        $this->assertSame(SponsoredTaskStatus::Draft, $task->status);

        // The status dialog posts to the console's action endpoint.
        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.console.action', ['sponsored-tasks', $id]), [
                'action' => 'status',
                'value' => SponsoredTaskStatus::Active->value,
            ])
            ->assertOk()
            ->assertJsonPath('row.badge.label', 'Live');

        $this->assertSame(SponsoredTaskStatus::Active, $task->refresh()->status);

        // And the live task is in the member feed straight away.
        $user = $this->user();
        $this->withToken($this->token($user))
            ->getJson('/api/v1/sponsored-tasks')
            ->assertOk()
            ->assertJsonPath('data.0.id', $id);
    }

    public function test_the_feature_switch_is_editable_from_the_settings_console(): void
    {
        $this->assertArrayHasKey(
            'sponsored_tasks.enabled',
            \App\Application\Settings\SystemSettingsSchema::groups()['sponsored']['settings']
        );

        $this->assertArrayHasKey(
            'app.auto_approve_sponsor_task.spent_time',
            \App\Application\Settings\SystemSettingsSchema::groups()['automation']['settings']
        );
    }

    /** @param array<string, mixed> $overrides */
    private function user(array $overrides = []): User
    {
        return User::factory()->create($overrides);
    }

    private function token(User $user): string
    {
        return $user->createToken('sponsored-task-test')->plainTextToken;
    }

    private function admin(): Admin
    {
        return Admin::query()->create([
            'full_name' => 'Content Admin',
            'email' => 'content-'.Str::lower(Str::random(6)).'@tlstore.test',
            'password' => 'StrongPassword!2345',
            'role' => 'content_admin',
            'status' => 'active',
        ]);
    }

    /** @param array<string, mixed> $overrides */
    private function task(array $overrides = []): SponsoredTask
    {
        return SponsoredTask::query()->create(array_merge([
            'title' => 'Facebook group post',
            'task_type' => SponsoredTaskType::Facebook->value,
            'instruction' => 'Copy the message and post the image in a group.',
            'share_message' => 'Join TL Store and start earning today.',
            'share_image' => null,
            'task_url' => 'https://tlstore.org/register',
            'currency' => 'USD',
            'task_reward' => 2,
            'total_share' => 0,
            'maximum_share' => null,
            'publish_date' => now()->toDateString(),
            'status' => SponsoredTaskStatus::Active->value,
        ], $overrides));
    }

    private function pendingSubmission(
        User $user,
        SponsoredTask $task,
        int $spentSeconds,
        int $uploadedMinutesAgo,
    ): SponsoredTaskSubmission {
        return SponsoredTaskSubmission::query()->create([
            'sponsored_task_id' => $task->id,
            'user_id' => $user->id,
            'status' => SponsoredTaskSubmission::STATUS_PENDING,
            'opened_at' => now()->subMinutes($uploadedMinutesAgo)->subSeconds($spentSeconds),
            'proof_uploaded_at' => now()->subMinutes($uploadedMinutesAgo),
            'spent_seconds' => $spentSeconds,
            'proof_path' => 'sponsored-task-proofs/'.$user->id.'/proof.jpg',
            'reward_minor' => $task->rewardMinor(),
            'reward_currency' => $task->currency,
        ]);
    }
}
