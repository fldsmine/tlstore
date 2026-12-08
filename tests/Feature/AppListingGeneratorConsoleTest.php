<?php

namespace Tests\Feature;

use App\Application\Actions\Marketplace\RunAppListingGeneration;
use App\Jobs\GenerateAppListingsJob;
use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\Country;
use App\Models\ExchangeRateSnapshot;
use App\Models\ListingGenerationRun;
use App\Models\ReviewQuestion;
use App\Models\ReviewTemplate;
use App\Models\ReviewTemplateVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Admin console → AI listing generator.
 *
 * The page is the operator's side of `php artisan listings:generate`: one card
 * per configured agent, each with its own count/artwork options and its own
 * button. Two rules shape the screen:
 *
 *   - an agent with no API key is listed but can never be run, because the
 *     command would skip it anyway;
 *   - nothing is generated without a published question template, so the page
 *     refuses the press instead of paying for a run that must fail.
 *
 * Runs are queued, so a press is asserted through the job and the recorded run
 * row; the command output is asserted through the action that runs it.
 */
class AppListingGeneratorConsoleTest extends TestCase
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

        ExchangeRateSnapshot::query()->create([
            'base_currency' => 'USD',
            'quote_currency' => 'NGN',
            'rate' => 1500,
            'source' => 'test',
            'is_fallback' => false,
            'fetched_at' => now(),
        ]);

        config([
            'ai-listings.agents' => [
                [
                    'name' => 'groq-llama',
                    'driver' => 'openai',
                    'base_url' => 'https://api.groq.com/openai/v1',
                    'model' => 'openai/gpt-oss-120b',
                    'api_key' => 'test-groq-key',
                    'temperature' => 0.8,
                    'weight' => 3,
                    'json_mode' => true,
                ],
                [
                    // Configured, listed, but never offered: there is no key.
                    'name' => 'deepseek-chat',
                    'driver' => 'openai',
                    'base_url' => 'https://api.deepseek.com/v1',
                    'model' => 'deepseek-chat',
                    'api_key' => null,
                    'temperature' => 0.9,
                    'weight' => 1,
                ],
            ],
            'ai-listings.count' => 1,
            'ai-listings.max_count' => 3,
            'ai-listings.require_images' => true,
        ]);
    }

    // -----------------------------------------------------------------------
    // The page
    // -----------------------------------------------------------------------

    public function test_only_agents_that_are_ready_get_a_card(): void
    {
        $this->publishedVersion();

        $response = $this->actingAs($this->admin('admin'), 'admin')
            ->get(route('admin.listings-generator.index'))
            ->assertOk();

        // The ready agent gets its own card, its options and its button.
        $response->assertSee('groq-llama')
            ->assertSee('openai/gpt-oss-120b')
            ->assertSee('https://api.groq.com/openai/v1')
            ->assertSee('Generate with groq-llama')
            ->assertSee('--agent=groq-llama')
            ->assertSee('1 of 2 agents ready');

        // The agent with no key is not offered a card or a button at all: the
        // page only shows what the command would accept.
        $response->assertDontSee('https://api.deepseek.com/v1')
            ->assertDontSee('Generate with deepseek-chat')
            ->assertDontSee('Add a key to enable');

        // It is still named, once, in the "configure more" call to action that
        // says how to make it available.
        $response->assertSee('1 of 2 configured agent(s) cannot be used yet')
            ->assertSee('deepseek-chat')
            ->assertSee('DEEPSEEK_API_KEY')
            ->assertSee(route('admin.settings.index', ['tab' => 'environment']));
    }

    public function test_the_configure_hint_disappears_once_every_agent_is_ready(): void
    {
        $this->publishedVersion();

        // Both agents get a key: nothing is missing, so nothing is advertised.
        config(['ai-listings.agents' => [
            [
                'name' => 'groq-llama',
                'driver' => 'openai',
                'base_url' => 'https://api.groq.com/openai/v1',
                'model' => 'openai/gpt-oss-120b',
                'api_key' => 'test-groq-key',
                'weight' => 3,
                'json_mode' => true,
            ],
            [
                'name' => 'deepseek-chat',
                'driver' => 'openai',
                'base_url' => 'https://api.deepseek.com/v1',
                'model' => 'deepseek-chat',
                'api_key' => 'test-deepseek-key',
                'weight' => 1,
            ],
        ]]);

        $this->actingAs($this->admin('admin'), 'admin')
            ->get(route('admin.listings-generator.index'))
            ->assertOk()
            ->assertSee('2 of 2 agents ready')
            ->assertSee('Generate with deepseek-chat')
            ->assertDontSee('cannot be used yet')
            ->assertDontSee('No agent is ready to use');
    }

    public function test_a_page_with_no_ready_agent_points_at_the_settings_page(): void
    {
        config(['ai-listings.agents' => [
            [
                'name' => 'groq-llama',
                'driver' => 'openai',
                'model' => 'openai/gpt-oss-120b',
                'api_key' => null,
            ],
        ]]);

        $this->actingAs($this->admin('admin'), 'admin')
            ->get(route('admin.listings-generator.index'))
            ->assertOk()
            ->assertSee('No agent is ready to use')
            ->assertSee(route('admin.settings.index', ['tab' => 'environment']))
            ->assertDontSee('Generate with groq-llama');
    }

    public function test_the_page_refuses_to_offer_a_run_without_a_published_template(): void
    {
        $response = $this->actingAs($this->admin('admin'), 'admin')
            ->get(route('admin.listings-generator.index'))
            ->assertOk();

        $response->assertSee('No published question template')
            ->assertSee('Blocked');
    }

    public function test_the_dashboard_carries_the_shortcut_and_the_sidebar_does_not(): void
    {
        $this->publishedVersion();

        $admin = $this->admin('admin');

        // The dashboard links to the generator at the top of the page, next to
        // "Platform operations".
        $this->actingAs($admin, 'admin')
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee(route('admin.listings-generator.index'))
            ->assertSee('Platform operations');

        // The page itself is not in the sidebar: the dashboard shortcut is the
        // way in, so the nav does not carry a second entry for it.
        $this->actingAs($admin, 'admin')
            ->get(route('admin.listings-generator.index'))
            ->assertOk()
            ->assertDontSee('<span class="nav-icon">⚡</span>AI listing generator', false);
    }

    // -----------------------------------------------------------------------
    // Queueing a run
    // -----------------------------------------------------------------------

    public function test_a_press_queues_the_command_for_that_one_agent(): void
    {
        Queue::fake();
        $this->publishedVersion();

        $admin = $this->admin('admin');

        $response = $this->actingAs($admin, 'admin')
            ->postJson(route('admin.listings-generator.run'), [
                'agent' => 'groq-llama',
                'count' => 2,
                'artwork' => 'require',
                'dry_run' => 1,
            ])
            ->assertStatus(201)
            ->assertJsonPath('run.agent', 'groq-llama')
            ->assertJsonPath('run.count', 2)
            ->assertJsonPath('run.status', 'queued')
            ->assertJsonPath('run.command', 'php artisan listings:generate --count=2 --agent=groq-llama --require-images --dry-run');

        $run = ListingGenerationRun::query()->sole();

        $this->assertSame($admin->id, $run->admin_id);
        $this->assertTrue($run->download_images);
        $this->assertTrue($run->require_images);
        $this->assertTrue($run->dry_run);
        $this->assertSame([
            '--count' => 2,
            '--agent' => 'groq-llama',
            '--require-images' => true,
            '--dry-run' => true,
        ], $run->commandParameters());

        Queue::assertPushed(GenerateAppListingsJob::class, fn (GenerateAppListingsJob $job): bool => $job->runId === $run->id);

        // Who ran a paid generation, with what, is an audit fact.
        $this->assertSame(1, AuditLog::query()->where('action', 'listing_generation.queued')->count());

        $response->assertJsonPath('run.actor', $admin->full_name);
    }

    public function test_artwork_can_be_left_on_the_agent_s_own_urls(): void
    {
        Queue::fake();
        $this->publishedVersion();

        $this->actingAs($this->admin('admin'), 'admin')
            ->postJson(route('admin.listings-generator.run'), [
                'agent' => 'groq-llama',
                'count' => 1,
                'artwork' => 'keep',
            ])
            ->assertStatus(201)
            ->assertJsonPath('run.command', 'php artisan listings:generate --count=1 --agent=groq-llama --no-images');

        $run = ListingGenerationRun::query()->sole();

        $this->assertFalse($run->download_images);
        $this->assertFalse($run->require_images);
        $this->assertArrayNotHasKey('--require-images', $run->commandParameters());
    }

    public function test_a_run_without_a_published_template_is_refused_before_it_costs_anything(): void
    {
        Queue::fake();

        $this->actingAs($this->admin('admin'), 'admin')
            ->postJson(route('admin.listings-generator.run'), [
                'agent' => 'groq-llama',
                'count' => 1,
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.agent.0', 'Nothing to generate into: publish a review-question template first.');

        Queue::assertNothingPushed();
        $this->assertSame(0, ListingGenerationRun::query()->count());
    }

    public function test_an_agent_without_a_key_cannot_be_run(): void
    {
        Queue::fake();
        $this->publishedVersion();

        $this->actingAs($this->admin('admin'), 'admin')
            ->postJson(route('admin.listings-generator.run'), [
                'agent' => 'deepseek-chat',
                'count' => 1,
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.agent.0', 'deepseek-chat cannot run yet. No API key. Set DEEPSEEK_API_KEY in the environment file.');

        Queue::assertNothingPushed();
    }

    public function test_an_unknown_agent_is_refused(): void
    {
        Queue::fake();
        $this->publishedVersion();

        $this->actingAs($this->admin('admin'), 'admin')
            ->postJson(route('admin.listings-generator.run'), [
                'agent' => 'not-an-agent',
                'count' => 1,
            ])
            ->assertStatus(422);

        Queue::assertNothingPushed();
    }

    public function test_the_count_cannot_exceed_the_configured_maximum(): void
    {
        Queue::fake();
        $this->publishedVersion();

        $this->actingAs($this->admin('admin'), 'admin')
            ->postJson(route('admin.listings-generator.run'), [
                'agent' => 'groq-llama',
                'count' => 9,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('count');

        Queue::assertNothingPushed();
    }

    public function test_the_same_agent_cannot_be_running_twice(): void
    {
        Queue::fake();
        $this->publishedVersion();

        $admin = $this->admin('admin');

        ListingGenerationRun::query()->create([
            'admin_id' => $admin->id,
            'agent' => 'groq-llama',
            'count' => 1,
            'download_images' => true,
            'require_images' => true,
            'status' => ListingGenerationRun::STATUS_RUNNING,
        ]);

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.listings-generator.run'), [
                'agent' => 'groq-llama',
                'count' => 1,
            ])
            ->assertStatus(409);

        Queue::assertNothingPushed();

        // Once the first attempt has finished, the agent is free again.
        ListingGenerationRun::query()->update([
            'status' => ListingGenerationRun::STATUS_SUCCEEDED,
            'finished_at' => now(),
        ]);

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.listings-generator.run'), [
                'agent' => 'groq-llama',
                'count' => 1,
            ])
            ->assertStatus(201);

        Queue::assertPushed(GenerateAppListingsJob::class);
    }

    // -----------------------------------------------------------------------
    // Running it
    // -----------------------------------------------------------------------

    public function test_the_command_output_is_recorded_on_the_run(): void
    {
        $run = $this->run(['count' => 1]);
        $captured = null;

        $output = implode("\n", [
            'Generating 1 listing(s); 1 agent(s) available, tried in weighted random order.',
            '  → asking groq-llama (openai/gpt-oss-120b)…',
            'Generated 1 listing(s) with groq-llama (openai/gpt-oss-120b).',
            'Saved 1 app listing(s), screenshot set(s), and active review campaign(s) to the database.',
        ]);

        $action = app(RunAppListingGeneration::class);
        $action->execute($run, function (array $parameters) use (&$captured, $output): array {
            $captured = $parameters;

            return ['exit_code' => 0, 'output' => $output];
        });

        $this->assertSame(['--count' => 1, '--agent' => 'groq-llama', '--require-images' => true], $captured);

        $run->refresh();

        $this->assertSame(ListingGenerationRun::STATUS_SUCCEEDED, $run->status);
        $this->assertSame(0, $run->exit_code);
        $this->assertStringContainsString('Saved 1 app listing(s)', (string) $run->output);
        $this->assertNotNull($run->started_at);
        $this->assertNotNull($run->finished_at);
        $this->assertTrue($run->isFinished());
        // The table shows the command's last word, not the whole table.
        $this->assertSame(
            'Saved 1 app listing(s), screenshot set(s), and active review campaign(s) to the database.',
            $run->headline()
        );
    }

    public function test_a_failed_run_keeps_the_error_it_printed(): void
    {
        $run = $this->run();

        app(RunAppListingGeneration::class)->execute($run, fn (): array => [
            'exit_code' => 1,
            'output' => "ERROR  No AI agent is ready. Set at least one API key and run `php artisan config:clear`.",
        ]);

        $run->refresh();

        $this->assertSame(ListingGenerationRun::STATUS_FAILED, $run->status);
        $this->assertSame(1, $run->exit_code);
        $this->assertSame('Failed', $run->statusLabel());
        $this->assertStringContainsString('No AI agent is ready', (string) $run->message);
        $this->assertStringContainsString('No AI agent is ready', (string) $run->output);
    }

    public function test_a_thrown_error_is_recorded_rather_than_lost_in_the_queue(): void
    {
        $run = $this->run();

        app(RunAppListingGeneration::class)->execute($run, function (): array {
            throw new \RuntimeException('Could not reach the provider.');
        });

        $run->refresh();

        $this->assertSame(ListingGenerationRun::STATUS_FAILED, $run->status);
        $this->assertNull($run->exit_code);
        $this->assertStringContainsString('Could not reach the provider.', (string) $run->message);
    }

    public function test_a_finished_run_is_not_generated_again(): void
    {
        $run = $this->run();
        $run->forceFill([
            'status' => ListingGenerationRun::STATUS_SUCCEEDED,
            'output' => 'Original output.',
            'finished_at' => now(),
        ])->save();

        (new GenerateAppListingsJob((int) $run->id))->handle(app(RunAppListingGeneration::class));

        $this->assertSame('Original output.', (string) $run->refresh()->output);
    }

    // -----------------------------------------------------------------------
    // Polling and access
    // -----------------------------------------------------------------------

    public function test_the_polling_endpoint_returns_the_console_output(): void
    {
        $run = $this->run();
        $run->forceFill([
            'status' => ListingGenerationRun::STATUS_SUCCEEDED,
            'exit_code' => 0,
            'output' => "Saved 1 app listing(s)…",
            'message' => 'Saved 1 app listing(s)…',
            'started_at' => now()->subSeconds(20),
            'finished_at' => now(),
        ])->save();

        $this->actingAs($this->admin('admin'), 'admin')
            ->getJson(route('admin.listings-generator.runs'))
            ->assertOk()
            ->assertJsonPath('runs.0.agent', 'groq-llama')
            ->assertJsonPath('runs.0.status_label', 'Generated')
            ->assertJsonPath('runs.0.status_tone', 'green')
            ->assertJsonPath('runs.0.output', 'Saved 1 app listing(s)…')
            ->assertJsonPath('runs.0.duration', '20s')
            ->assertJsonPath('runs.0.command', 'php artisan listings:generate --count=1 --agent=groq-llama --require-images')
            ->assertJsonPath('pending', 0);
    }

    public function test_only_operators_can_reach_the_generator(): void
    {
        $this->publishedVersion();

        $this->actingAs($this->admin('moderator'), 'admin')
            ->get(route('admin.listings-generator.index'))
            ->assertForbidden();

        $this->actingAs($this->admin('content_admin'), 'admin')
            ->getJson(route('admin.listings-generator.runs'))
            ->assertForbidden();

        $this->actingAs($this->admin('developer'), 'admin')
            ->get(route('admin.listings-generator.index'))
            ->assertOk();
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function run(array $attributes = []): ListingGenerationRun
    {
        return ListingGenerationRun::query()->create(array_merge([
            'admin_id' => $this->admin('admin')->id,
            'agent' => 'groq-llama',
            'count' => 1,
            'download_images' => true,
            'require_images' => true,
            'dry_run' => false,
            'status' => ListingGenerationRun::STATUS_QUEUED,
        ], $attributes));
    }

    /** One published template version with a question — what the command needs. */
    private function publishedVersion(): ReviewTemplateVersion
    {
        static $counter = 0;
        $counter++;

        $template = ReviewTemplate::query()->create([
            'template_key' => 'generator_'.$counter,
            'name' => 'Generator Review',
            'status' => 'published',
        ]);

        $version = ReviewTemplateVersion::query()->create([
            'review_template_id' => $template->id,
            'version' => $counter,
            'status' => 'published',
            'published_at' => now(),
        ]);

        $question = ReviewQuestion::query()->create([
            'question_key' => 'generator_question_'.$counter,
            'step_name' => 'First look',
            'step_order' => 1,
            'question_order' => 1,
            'prompt' => 'Do the screenshots match the app?',
            'type' => 'single_choice',
            'options' => ['Yes, they match', 'Not really'],
        ]);

        DB::table('review_template_version_questions')->insert([
            'review_template_version_id' => $version->id,
            'review_question_id' => $question->id,
            'step_order' => 1,
            'step_name' => 'First look',
            'question_order' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $version;
    }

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
}
