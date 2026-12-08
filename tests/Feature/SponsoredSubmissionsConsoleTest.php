<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\ExchangeRateSnapshot;
use App\Models\LedgerEntry;
use App\Models\Notification;
use App\Models\SponsoredTask;
use App\Models\SponsoredTaskSubmission;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Sponsored submissions: the participants list behind the sponsored-tasks
 * console, and the place a proof the auto-approver has not reached yet is
 * decided by hand.
 *
 * The rule that shapes the screen is that a verdict is final: a decided proof
 * keeps its answer and offers nothing, while a waiting one offers approve or
 * reject with an optional note. The other rule is that a task cannot be deleted
 * out from under somebody who is still waiting on a verdict.
 */
class SponsoredSubmissionsConsoleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        \App\Models\Country::query()->firstOrCreate(['code' => 'NG'], [
            'name' => 'Nigeria',
            'default_currency' => 'NGN',
            'is_available' => true,
        ]);

        ExchangeRateSnapshot::query()->create([
            'base_currency' => 'USD',
            'quote_currency' => 'NGN',
            'rate' => 1500,
            'source' => 'test',
            'is_fallback' => false,
            'fetched_at' => now(),
        ]);

        // Proofs are uploaded to the private disk (`storage/app/private`) and
        // streamed back through the console, never served from /storage/.
        Storage::fake('local');
        Storage::fake('public');
    }

    public function test_the_console_lists_every_participant_by_name(): void
    {
        $task = $this->task();
        $chioma = $this->submission($this->user('Chioma Okafor'), $task, [
            'status' => SponsoredTaskSubmission::STATUS_APPROVED,
            'decided_at' => now(),
            'awarded_minor' => 300000,
            'awarded_currency' => 'NGN',
        ]);
        $this->submission($this->user('Bola Adeyemi'), $task);

        $admin = $this->admin();

        $this->actingAs($admin, 'admin')
            ->get(route('admin.console.index', 'sponsored-submissions'))
            ->assertOk()
            ->assertSee('window.TL_CONSOLE', false);

        $this->actingAs($admin, 'admin')
            ->getJson(route('admin.console.data', 'sponsored-submissions'))
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonStructure([
                'items' => [['id', 'title', 'subtitle', 'badge' => ['label', 'tone'], 'facts', 'status' => ['key', 'value_label', 'options']]],
                'meta' => ['current_page', 'last_page', 'per_page', 'total'],
                'stats' => [['label', 'value', 'icon']],
            ]);

        // Newest first: Bola has the later row.
        $this->actingAs($admin, 'admin')
            ->getJson(route('admin.console.data', 'sponsored-submissions'))
            ->assertJsonPath('items.0.title', 'Bola Adeyemi')
            ->assertJsonPath('items.0.badge.label', 'Awaiting review')
            ->assertJsonPath('items.0.proof.label', 'View proof')
            ->assertJsonPath('items.0.status.key', 'decision')
            ->assertJsonCount(2, 'items.0.status.options')
            ->assertJsonPath('items.1.title', 'Chioma Okafor')
            ->assertJsonPath('items.1.badge.label', 'Approved')
            // A decided proof keeps its label and loses the choice.
            ->assertJsonCount(0, 'items.1.status.options');

        // The member's own name is searchable, and so is the task.
        $this->actingAs($admin, 'admin')
            ->getJson(route('admin.console.data', 'sponsored-submissions').'?q=chioma')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('items.0.id', $chioma->id);

        $this->actingAs($admin, 'admin')
            ->getJson(route('admin.console.data', 'sponsored-submissions').'?q='.urlencode($task->title))
            ->assertOk()
            ->assertJsonPath('meta.total', 2);

        $this->actingAs($admin, 'admin')
            ->getJson(route('admin.console.data', 'sponsored-submissions').'?status=approved')
            ->assertOk()
            ->assertJsonPath('meta.total', 1);

        $this->actingAs($admin, 'admin')
            ->getJson(route('admin.console.data', 'sponsored-submissions').'?task='.$task->id)
            ->assertOk()
            ->assertJsonPath('meta.total', 2);
    }

    public function test_the_console_only_lists_what_the_content_team_may_see(): void
    {
        $this->get(route('admin.console.index', 'sponsored-submissions'))
            ->assertRedirect(route('admin.login'));

        $this->actingAs($this->admin('finance'), 'admin')
            ->getJson(route('admin.console.data', 'sponsored-submissions'))
            ->assertForbidden();

        $this->actingAs($this->admin('content_admin'), 'admin')
            ->getJson(route('admin.console.data', 'sponsored-submissions'))
            ->assertOk();
    }

    public function test_an_admin_approves_a_waiting_proof_and_the_bonus_wallet_is_paid(): void
    {
        $user = $this->user('Chioma Okafor');
        $task = $this->task(['currency' => 'USD', 'task_reward' => 2]);
        $submission = $this->submission($user, $task);

        $response = $this->actingAs($this->admin(), 'admin')
            ->postJson(route('admin.console.action', ['sponsored-submissions', $submission->id]), [
                'action' => 'decision',
                'value' => 'approved',
                'reason' => 'Post verified on the group.',
            ])
            ->assertOk()
            ->assertJsonPath('row.badge.label', 'Approved')
            ->assertJsonPath('row.status.value', 'approved')
            ->assertJsonCount(0, 'row.status.options');

        $this->assertSame($submission->id, (int) $response->json('row.id'));

        $submission->refresh();
        $this->assertSame(SponsoredTaskSubmission::STATUS_APPROVED, $submission->status);
        $this->assertSame('manual_approved', $submission->decision_code);
        $this->assertSame('Post verified on the group.', $submission->decision_reason);
        $this->assertNotNull($submission->decided_at);

        // 2 USD at 1500 NGN per USD, into the bonus wallet.
        $this->assertSame('NGN', $submission->awarded_currency);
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

        $this->assertSame(1, (int) $task->refresh()->total_share);
        $this->assertSame(
            'approved',
            Transaction::query()->where('reference', 'sponsored-task-submission:'.$submission->id)->value('status')
        );

        $this->assertSame(1, Notification::query()
            ->where('user_id', $user->id)
            ->where('type', 'sponsored_task_decision')
            ->count());

        // The manual verdict is audited against the admin who made it.
        $this->assertSame(1, AuditLog::query()
            ->where('action', 'sponsored_task.approved')
            ->where('entity_type', 'sponsored_task_submission')
            ->count());
    }

    public function test_an_admin_rejects_a_proof_and_the_note_reaches_the_member(): void
    {
        $user = $this->user('Bola Adeyemi');
        $task = $this->task();
        $submission = $this->submission($user, $task);

        $this->actingAs($this->admin(), 'admin')
            ->postJson(route('admin.console.action', ['sponsored-submissions', $submission->id]), [
                'action' => 'decision',
                'value' => 'rejected',
                'reason' => 'The screenshot does not show the post.',
            ])
            ->assertOk()
            ->assertJsonPath('row.badge.label', 'Rejected');

        $submission->refresh();
        $this->assertSame(SponsoredTaskSubmission::STATUS_REJECTED, $submission->status);
        $this->assertSame('manual_rejected', $submission->decision_code);
        $this->assertSame('The screenshot does not show the post.', $submission->decision_reason);
        $this->assertNull($submission->awarded_minor);

        $this->assertSame(0, LedgerEntry::query()->where('source_type', 'sponsored_task_submission')->count());
        $this->assertSame(0, (int) $task->refresh()->total_share);

        $notification = Notification::query()
            ->where('user_id', $user->id)
            ->where('type', 'sponsored_task_decision')
            ->firstOrFail();

        $this->assertStringContainsString('does not show the post', (string) $notification->body);
    }

    public function test_a_proof_cannot_be_decided_twice(): void
    {
        $submission = $this->submission($this->user('Ada Obi'), $this->task(), [
            'status' => SponsoredTaskSubmission::STATUS_APPROVED,
            'decided_at' => now(),
        ]);

        $this->actingAs($this->admin(), 'admin')
            ->postJson(route('admin.console.action', ['sponsored-submissions', $submission->id]), [
                'action' => 'decision',
                'value' => 'rejected',
            ])
            ->assertStatus(422);

        $this->assertSame(
            SponsoredTaskSubmission::STATUS_APPROVED,
            $submission->refresh()->status
        );
    }

    public function test_the_console_cannot_create_or_edit_submissions(): void
    {
        $admin = $this->admin();
        $submission = $this->submission($this->user('Ada Obi'), $this->task());

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.console.store', 'sponsored-submissions'), [])
            ->assertForbidden();

        $this->actingAs($admin, 'admin')
            ->patchJson(route('admin.console.update', ['sponsored-submissions', $submission->id]), [])
            ->assertForbidden();

        $this->actingAs($admin, 'admin')
            ->deleteJson(route('admin.console.destroy', ['sponsored-submissions', $submission->id]))
            ->assertForbidden();
    }

    public function test_a_task_with_a_waiting_proof_cannot_be_deleted(): void
    {
        $task = $this->task();
        $this->submission($this->user('Chioma Okafor'), $task);

        $this->actingAs($this->admin(), 'admin')
            ->deleteJson(route('admin.console.destroy', ['sponsored-tasks', $task->id]))
            ->assertStatus(409)
            ->assertJsonPath(
                'message',
                'A member proof on this task has not been decided yet. Approve or reject it in Sponsored submissions first — deleting the task now would strand it.'
            );

        $this->assertNull(SponsoredTask::query()->find($task->id)?->deleted_at);

        // The card says so too, so the console does not offer a button that
        // would only fail.
        $row = $this->actingAs($this->admin(), 'admin')
            ->getJson(route('admin.console.data', 'sponsored-tasks'))
            ->assertOk()
            ->json('items.0');

        $this->assertTrue($row['delete_blocked']);
        $this->assertIsString($row['delete_blocked_reason']);
    }

    public function test_a_task_whose_proofs_are_all_decided_can_be_deleted(): void
    {
        $task = $this->task();
        $this->submission($this->user('Chioma Okafor'), $task, [
            'status' => SponsoredTaskSubmission::STATUS_REJECTED,
            'decision_code' => 'insufficient_time',
            'decided_at' => now(),
        ]);

        $this->actingAs($this->admin(), 'admin')
            ->deleteJson(route('admin.console.destroy', ['sponsored-tasks', $task->id]))
            ->assertOk();

        $this->assertTrue(SponsoredTask::withTrashed()->findOrFail($task->id)->trashed());

        // The participants list outlives the task it belonged to.
        $this->assertSame(1, SponsoredTaskSubmission::query()->where('sponsored_task_id', $task->id)->count());
    }

    public function test_a_task_with_participants_is_never_hard_deleted(): void
    {
        $task = $this->task();
        $this->submission($this->user('Chioma Okafor'), $task, [
            'status' => SponsoredTaskSubmission::STATUS_APPROVED,
            'decided_at' => now(),
            'awarded_minor' => 300000,
            'awarded_currency' => 'NGN',
        ]);

        $this->assertFalse($task->forceDelete());

        $this->assertDatabaseHas('sponsored_tasks', [
            'id' => $task->id,
            'deleted_at' => null,
        ]);
    }

    public function test_the_console_previews_a_private_proof_through_its_own_route(): void
    {
        $task = $this->task();
        $submission = $this->submission($this->user('Chioma Okafor'), $task);

        $admin = $this->admin();

        // The card advertises the streamed route, not a /storage/ URL: the
        // upload sits in storage/app/private, which no public path can reach.
        $this->actingAs($admin, 'admin')
            ->getJson(route('admin.console.data', 'sponsored-submissions'))
            ->assertOk()
            ->assertJsonPath(
                'items.0.proof.url',
                route('admin.console.sponsored-submissions.proof', $submission->id),
            )
            ->assertJsonPath(
                'items.0.proof.download_url',
                route('admin.console.sponsored-submissions.proof', ['submission' => $submission->id, 'download' => 1]),
            )
            ->assertJsonPath('items.0.proof.type', 'image')
            ->assertJsonPath('items.0.proof.mime', 'image/jpeg')
            ->assertJsonPath(
                'items.0.media',
                route('admin.console.sponsored-submissions.proof', $submission->id),
            );

        // Inline by default, so the preview dialog can paint it…
        $inline = $this->actingAs($admin, 'admin')
            ->get(route('admin.console.sponsored-submissions.proof', $submission->id))
            ->assertOk();
        $this->assertStringStartsWith('inline', (string) $inline->headers->get('content-disposition'));
        $this->assertStringStartsWith('image/jpeg', (string) $inline->headers->get('content-type'));
        $this->assertSame($this->jpeg(), $inline->streamedContent());

        // …and `download=1` is the explicit save.
        $attachment = $this->actingAs($admin, 'admin')
            ->get(route('admin.console.sponsored-submissions.proof', ['submission' => $submission->id, 'download' => 1]))
            ->assertOk();
        $this->assertStringStartsWith('attachment', (string) $attachment->headers->get('content-disposition'));

        // The proof is member evidence: only the area that runs the console may
        // read it.
        $this->actingAs($this->admin('finance'), 'admin')
            ->get(route('admin.console.sponsored-submissions.proof', $submission->id))
            ->assertForbidden();
    }

    public function test_a_proof_missing_from_the_disk_is_not_advertised(): void
    {
        $task = $this->task();

        // A row written without an upload on disk (a failed transfer, a cleaned
        // storage dir) must not offer a preview that 404s.
        $submission = SponsoredTaskSubmission::query()->create([
            'sponsored_task_id' => $task->id,
            'user_id' => $this->user('Bola Adeyemi')->id,
            'status' => SponsoredTaskSubmission::STATUS_PENDING,
            'opened_at' => now()->subMinutes(12),
            'proof_uploaded_at' => now()->subMinutes(2),
            'spent_seconds' => 600,
            'proof_path' => 'sponsored-task-proofs/999/gone.jpg',
            'reward_minor' => 200,
            'reward_currency' => 'USD',
        ]);

        $admin = $this->admin();

        $this->actingAs($admin, 'admin')
            ->getJson(route('admin.console.data', 'sponsored-submissions'))
            ->assertOk()
            ->assertJsonPath('items.0.proof', null)
            ->assertJsonPath('items.0.media', null);

        $this->actingAs($admin, 'admin')
            ->get(route('admin.console.sponsored-submissions.proof', $submission->id))
            ->assertNotFound();
    }

    public function test_a_proof_stored_on_the_public_disk_still_previews(): void
    {
        $task = $this->task();
        $submission = SponsoredTaskSubmission::query()->create([
            'sponsored_task_id' => $task->id,
            'user_id' => $this->user('Ada Obi')->id,
            'status' => SponsoredTaskSubmission::STATUS_PENDING,
            'opened_at' => now()->subMinutes(12),
            'proof_uploaded_at' => now()->subMinutes(2),
            'spent_seconds' => 600,
            'proof_path' => 'sponsored-task-proofs/ada/proof.jpg',
            'reward_minor' => 200,
            'reward_currency' => 'USD',
        ]);

        // An installation that uploaded while FILESYSTEM_DISK was public keeps
        // working: the disk is asked, never assumed.
        Storage::disk('public')->put((string) $submission->proof_path, $this->jpeg());

        $this->actingAs($this->admin(), 'admin')
            ->get(route('admin.console.sponsored-submissions.proof', $submission->id))
            ->assertOk();
    }

    private function user(string $name): User
    {
        return User::factory()->create(['full_name' => $name]);
    }

    private function admin(string $role = 'content_admin'): Admin
    {
        return Admin::query()->create([
            'full_name' => ucfirst($role).' Admin',
            'email' => $role.'-'.Str::lower(Str::random(6)).'@tlstore.test',
            'password' => 'StrongPassword!2345',
            'role' => $role,
            'status' => 'active',
        ]);
    }

    /** @param array<string, mixed> $overrides */
    private function task(array $overrides = []): SponsoredTask
    {
        return SponsoredTask::query()->create(array_merge([
            'title' => 'Facebook group post',
            'task_type' => 'facebook',
            'instruction' => 'Copy the message and post the image in a group.',
            'share_message' => 'Join TL Store and start earning today.',
            'share_image' => null,
            'task_url' => 'https://tlstore.org/register',
            'currency' => 'USD',
            'task_reward' => 2,
            'total_share' => 0,
            'maximum_share' => null,
            'publish_date' => now()->toDateString(),
            'status' => 'active',
        ], $overrides));
    }

    /** @param array<string, mixed> $overrides */
    private function submission(User $user, SponsoredTask $task, array $overrides = []): SponsoredTaskSubmission
    {
        $submission = SponsoredTaskSubmission::query()->create(array_merge([
            'sponsored_task_id' => $task->id,
            'user_id' => $user->id,
            'status' => SponsoredTaskSubmission::STATUS_PENDING,
            'opened_at' => now()->subMinutes(12),
            'proof_uploaded_at' => now()->subMinutes(2),
            'spent_seconds' => 600,
            'proof_path' => 'sponsored-task-proofs/'.$user->id.'/proof.jpg',
            'reward_minor' => 200,
            'reward_currency' => 'USD',
        ], $overrides));

        // A row only advertises a proof when the upload really is on the disk.
        $this->storeProof($submission);

        return $submission;
    }

    /** Writes the row's proof where the API would have put it. */
    private function storeProof(SponsoredTaskSubmission $submission, ?string $path = null): void
    {
        $path = $path ?? (string) $submission->proof_path;

        if (trim($path) === '') {
            return;
        }

        Storage::disk('local')->put($path, $this->jpeg());
    }

    /** A 1×1 JPEG, so the streamed response has a believable type. */
    private function jpeg(): string
    {
        return (string) base64_decode(
            '/9j/4AAQSkZJRgABAQEAYABgAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0a'
            .'HBwgJC4nICIsIxwcKDcpLDAxNDQ0Hyc5PTgyPC4zNDL/wAALCAABAAEBAREA/8QAFAABAAAA'
            .'AAAAAAAAAAAAAAAACf/EABQQAQAAAAAAAAAAAAAAAAAAAAD/2gAIAQEAAD8AKp//2Q==',
            true,
        );
    }
}
