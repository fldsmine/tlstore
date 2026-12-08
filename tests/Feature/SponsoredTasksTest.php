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
