<?php

namespace Tests\Feature;

use App\Features\Notifications\Services\NotificationTemplateService;
use App\Models\NotificationTemplate;
use Database\Seeders\NotificationTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use Tests\TestCase;

/**
 * The shipped wording for every notification event.
 *
 * The contract these tests pin down: each `act` has a designed HTML email body
 * and a plain-text push copy, every shortcode it uses is a key the producing
 * action actually attaches, the sanitizer the console and the mailer both run
 * keeps the layout, and a later deploy refreshes only the bodies nobody edited.
 */
class NotificationTemplateBodiesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        (new NotificationTemplateSeeder())->run();
    }

    public function test_every_shipped_event_reaches_the_database(): void
    {
        $shipped = (new NotificationTemplateSeeder())->shipped();

        // One row per event; add the new act to the seeder when the count grows.
        $this->assertCount(22, $shipped);
        $this->assertEqualsCanonicalizing(
            array_keys($shipped),
            NotificationTemplate::query()->pluck('act')->all(),
        );
    }

    public function test_each_event_carries_a_designed_body_and_a_plain_text_push_copy(): void
    {
        foreach (NotificationTemplate::query()->orderBy('act')->get() as $template) {
            $email = (string) $template->email_body;
            $push = (string) $template->firebase_body;

            $this->assertNotEmpty($template->subject, $template->act.' needs a subject');

            // Designed HTML, not the old "Hello {{fullname}} … Thanks" paragraph.
            $this->assertStringContainsString('<h2', $email, $template->act);
            $this->assertStringContainsString('<table', $email, $template->act);
            $this->assertStringNotContainsString('Hello {{fullname}}', $email, $template->act);

            // Every event email tells the member what happens next; the welcome
            // mail uses its three-step onboarding card instead.
            if ($template->act !== 'welcome') {
                $this->assertStringContainsString('What happens next', $email, $template->act);
            }

            if ($template->act === 'password_reset') {
                // A security mail: the reset code, no marketing button.
                $this->assertStringContainsString('{{code}}', $email);
                $this->assertStringNotContainsString('href=', $email);
                $this->assertFalse($template->firebase_status);
                $this->assertSame('', $push);

                continue;
            }

            $this->assertTrue($template->email_status, $template->act);
            $this->assertTrue($template->firebase_status, $template->act);

            // One promotional block with its own call to action, to the site root.
            $this->assertSame(1, substr_count($email, 'background-color:#21a976'), $template->act.' should carry one call to action');
            $this->assertStringContainsString('href="{{site_url}}"', $email, $template->act);

            // Push copy is plain text and richer than a one-liner.
            $this->assertStringNotContainsString('<', $push, $template->act);
            $this->assertGreaterThan(60, mb_strlen($push), $template->act.' push copy is too thin');
            $this->assertStringContainsString('{{', $push, $template->act.' push copy should name the event facts');
        }
    }

    public function test_shortcodes_are_derived_from_the_subject_body_and_push_copy(): void
    {
        foreach (NotificationTemplate::query()->orderBy('act')->get() as $template) {
            $text = $template->subject."\n".$template->email_body."\n".$template->firebase_body;
            preg_match_all('/\{\{\s*([a-zA-Z0-9_.-]+)\s*\}\}/', (string) $text, $matches);

            $this->assertEqualsCanonicalizing(
                array_values(array_unique($matches[1])),
                array_keys((array) $template->shortcodes),
                $template->act.' shortcodes drifted from the copy',
            );
        }
    }

    public function test_bodies_survive_the_sanitiser_and_render_without_leftover_tokens(): void
    {
        $service = app(NotificationTemplateService::class);
        $render = new ReflectionMethod(NotificationTemplateService::class, 'renderHtml');
        $render->setAccessible(true);

        foreach (NotificationTemplate::query()->orderBy('act')->get() as $template) {
            $clean = $service->sanitizeTemplateHtml((string) $template->email_body);

            // The layout is made of tables, inline colours and a token link.
            $this->assertStringContainsString('<h2', $clean, $template->act);
            $this->assertStringContainsString('<table', $clean, $template->act);
            $this->assertStringContainsString('border-radius', $clean, $template->act);

            $context = array_fill_keys(array_keys((array) $template->shortcodes), 'Sample');
            $context['site_url'] = 'https://example.test';
            $context['code'] = '123456';
            $context['amount'] = '1,500.00';
            $context['currency'] = 'NGN';

            $html = (string) $render->invoke($service, (string) $template->email_body, $context);

            $this->assertStringNotContainsString('{{', $html, $template->act.' left a shortcode unsubstituted');
            $this->assertStringContainsString('<table', $html, $template->act);

            if ($template->act !== 'password_reset') {
                $this->assertStringContainsString('href="https://example.test"', $html, $template->act);
            }

            // Push copy renders the same way, as plain text.
            $push = (string) $service->render((string) $template->firebase_body, $context);
            if ($push !== '') {
                $this->assertStringNotContainsString('{{', $push, $template->act.' push copy');
            }
        }
    }

    public function test_re_running_the_seeder_keeps_edits_and_does_not_duplicate(): void
    {
        NotificationTemplate::query()->where('act', 'withdrawal_decision')->update([
            'email_body' => '<p style="color:#0b3d2c">Rewritten in the console</p>',
            'firebase_status' => false,
        ]);

        (new NotificationTemplateSeeder())->run();

        $template = NotificationTemplate::query()->where('act', 'withdrawal_decision')->firstOrFail();
        $this->assertSame('<p style="color:#0b3d2c">Rewritten in the console</p>', $template->email_body);
        $this->assertFalse($template->firebase_status);
        $this->assertSame(22, NotificationTemplate::query()->count());
    }

    public function test_the_refresh_migration_only_replaces_untouched_bodies(): void
    {
        // A database provisioned before the design refresh: plain text in both
        // channels, with the email channel switched off by an administrator.
        NotificationTemplate::query()->where('act', 'topup_completed')->update([
            'subject' => 'Top-up received · {{amount}} {{currency}}',
            'email_body' => "Hello {{fullname}},\n\nYour top-up of {{amount}} {{currency}} has been added to your Top-up Funds wallet.\n\n{{site_name}}",
            'firebase_body' => 'Old push copy',
            'email_status' => false,
            'firebase_status' => false,
        ]);

        // An administrator's own HTML body must never be overwritten.
        NotificationTemplate::query()->where('act', 'review_decision')->update([
            'subject' => 'Our own subject',
            'email_body' => '<p style="color:#0b3d2c">Written by an administrator</p>',
            'firebase_body' => 'Administrator push copy',
        ]);

        $migration = require database_path('migrations/2026_12_11_090000_refresh_notification_template_bodies.php');
        $migration->up();

        $refreshed = NotificationTemplate::query()->where('act', 'topup_completed')->firstOrFail();
        $this->assertStringContainsString('<table', (string) $refreshed->email_body);
        $this->assertStringContainsString('What happens next', (string) $refreshed->email_body);
        $this->assertStringNotContainsString('Old push copy', (string) $refreshed->firebase_body);
        $this->assertArrayHasKey('reference', (array) $refreshed->shortcodes);

        // The switches are the administrator's, not the template's.
        $this->assertFalse($refreshed->email_status);
        $this->assertFalse($refreshed->firebase_status);

        $edited = NotificationTemplate::query()->where('act', 'review_decision')->firstOrFail();
        $this->assertSame('<p style="color:#0b3d2c">Written by an administrator</p>', $edited->email_body);
        $this->assertSame('Administrator push copy', $edited->firebase_body);
        $this->assertSame('Our own subject', $edited->subject);
    }
}
