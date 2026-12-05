<?php

namespace Tests\Feature;

use App\Features\Notifications\Services\EmailLayout;
use App\Features\Notifications\Services\NotificationTemplateService;
use App\Models\Admin;
use App\Models\Country;
use App\Models\Notification;
use App\Models\NotificationTemplate;
use App\Models\SocialHandle;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\UserNotificationPreference;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The shared email layout: every `notification_templates.email_body` is wrapped
 * in one editable header, platform prompt and footer.
 */
class AdminEmailLayoutTest extends TestCase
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

    public function test_the_layout_page_requires_an_admin_session(): void
    {
        $this->get(route('admin.notifications.email-template'))->assertRedirect(route('admin.login'));
        $this->get(route('admin.notifications.email-template.preview'))->assertRedirect(route('admin.login'));
    }

    public function test_the_layout_page_renders_the_form_the_preview_and_the_link_back(): void
    {
        $response = $this->actingAs($this->admin(), 'admin')
            ->get(route('admin.notifications.email-template'))
            ->assertOk();

        $response->assertSee('Global email layout');
        $response->assertSee('Platform prompt');
        $response->assertSee('Show the platform social handles');
        $response->assertSee(route('admin.notifications.email-template.preview'), false);
        $response->assertSee(route('admin.notifications.index'), false);
    }

    public function test_the_notifications_page_links_to_the_layout(): void
    {
        $this->actingAs($this->admin(), 'admin')
            ->get(route('admin.notifications.index'))
            ->assertOk()
            ->assertSee(route('admin.notifications.email-template'), false);
    }

    public function test_saving_the_layout_persists_every_field_and_is_audited(): void
    {
        $this->actingAs($this->admin(), 'admin')
            ->patch(route('admin.notifications.email-template.update'), $this->formValues([
                'brand_name' => 'TrustLens',
                'promo_title' => 'There is a new task waiting',
                'support_email' => 'help@tlstore.test',
                'show_social_links' => '1',
            ]))
            ->assertRedirect(route('admin.notifications.email-template'))
            ->assertSessionHas('success');

        $stored = SystemSetting::query()->where('setting_key', EmailLayout::SETTING_KEY)->firstOrFail();
        $this->assertSame('TrustLens', $stored->value['brand_name']);
        $this->assertSame('There is a new task waiting', $stored->value['promo_title']);
        $this->assertSame('help@tlstore.test', $stored->value['support_email']);
        $this->assertTrue($stored->value['promo_enabled']);
        $this->assertTrue($stored->value['show_social_links']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'email_layout.updated', 'entity_type' => 'SystemSetting']);
    }

    public function test_unchecked_switches_are_stored_as_false(): void
    {
        $values = $this->formValues();
        unset($values['promo_enabled'], $values['show_social_links']);

        $this->actingAs($this->admin(), 'admin')
            ->patch(route('admin.notifications.email-template.update'), $values)
            ->assertRedirect();

        $stored = SystemSetting::query()->where('setting_key', EmailLayout::SETTING_KEY)->firstOrFail();
        $this->assertFalse($stored->value['promo_enabled']);
        $this->assertFalse($stored->value['show_social_links']);
    }

    public function test_the_preview_wraps_the_body_in_the_header_prompt_and_footer(): void
    {
        $this->seedSocialHandle('Telegram', 'https://t.me/tlstore');
        app(EmailLayout::class)->save([
            'brand_name' => 'TrustLens',
            'promo_title' => 'Keep earning on the go',
            'promo_cta_label' => 'Open TrustLens',
            'promo_cta_url' => 'https://tlstore.org/app',
            'footer_note' => 'Sent because you have a TrustLens account.',
            'support_email' => 'help@tlstore.test',
        ]);

        $html = $this->actingAs($this->admin(), 'admin')
            ->get(route('admin.notifications.email-template.preview'))
            ->assertOk()
            ->assertHeader('Content-Type', 'text/html; charset=utf-8')
            ->getContent();

        // Header
        $this->assertStringContainsString('images/logo.png', $html);
        $this->assertStringContainsString('Review · Share · Earn', $html);
        // Body (sample)
        $this->assertStringContainsString('Review approved: Sample App', $html);
        // Standing platform prompt
        $this->assertStringContainsString('Keep earning on the go', $html);
        $this->assertStringContainsString('Open TrustLens', $html);
        $this->assertStringContainsString('https://tlstore.org/app', $html);
        // Footer
        $this->assertStringContainsString('Telegram', $html);
        $this->assertStringContainsString('https://t.me/tlstore', $html);
        $this->assertStringContainsString('Sent because you have a TrustLens account.', $html);
        $this->assertStringContainsString('mailto:help@tlstore.test', $html);
    }

    public function test_the_preview_can_render_one_event_template_body(): void
    {
        $template = $this->template([
            'act' => 'review_decision',
            'name' => 'App review decision',
            'subject' => 'Review update',
            'email_body' => '<p>Hello {{fullname}}, your review of {{app_name}} was {{status}}.</p>',
        ]);

        $html = $this->actingAs($this->admin(), 'admin')
            ->get(route('admin.notifications.email-template.preview', ['template' => $template->id]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Hello Taylor Reviewer, your review of Sample App was approved.', $html);
    }

    public function test_the_preview_changes_button_renders_unsaved_values_without_saving(): void
    {
        $html = $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.notifications.email-template.preview-changes'), $this->formValues([
                'brand_name' => 'Draft Brand',
                'promo_title' => 'Unsaved prompt',
            ]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Draft Brand', $html);
        $this->assertStringContainsString('Unsaved prompt', $html);
        $this->assertSame(0, SystemSetting::query()->where('setting_key', EmailLayout::SETTING_KEY)->count());
    }

    public function test_unsafe_links_and_malformed_colours_fall_back_to_safe_values(): void
    {
        $values = app(EmailLayout::class)->save([
            'promo_cta_url' => 'javascript:alert(1)',
            'privacy_url' => 'not a url',
            'logo_url' => 'javascript:alert(2)',
            'accent_color' => 'red',
        ]);

        $this->assertSame('', $values['promo_cta_url']);
        $this->assertSame('', $values['privacy_url']);
        $this->assertSame('', $values['logo_url']);
        $this->assertSame('#21a976', $values['accent_color']);

        $html = app(EmailLayout::class)->render('<p>Body</p>');
        $this->assertStringNotContainsString('javascript:', $html);
    }

    public function test_the_layout_escapes_admin_text_but_keeps_the_template_body(): void
    {
        app(EmailLayout::class)->save(['footer_note' => '<script>alert(1)</script> Trusted note']);

        $html = app(EmailLayout::class)->render('<p><strong>Bold body</strong></p>');

        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringContainsString('<p><strong>Bold body</strong></p>', $html);
    }

    public function test_every_notification_email_is_wrapped_in_the_saved_layout(): void
    {
        config(['mail.default' => 'array']);

        app(EmailLayout::class)->save([
            'brand_name' => 'TrustLens',
            'promo_title' => 'Standing platform prompt',
            'footer_note' => 'Layout footer marker.',
        ]);

        SystemSetting::query()->create([
            'setting_key' => 'notifications.email.enabled',
            'value' => ['enabled' => true],
            'is_public' => false,
        ]);

        $user = User::factory()->create(['full_name' => 'Taylor Reviewer']);
        UserNotificationPreference::query()->create([
            'user_id' => $user->id,
            'category' => 'reviews',
            'push_enabled' => true,
            'email_enabled' => true,
        ]);

        $template = $this->template([
            'act' => 'review_decision',
            'name' => 'App review decision',
            'subject' => 'Review update',
            'email_body' => '<p>Body marker for {{fullname}}.</p>',
            'email_status' => true,
        ]);

        $notification = Notification::withoutEvents(static fn (): Notification => Notification::query()->create([
            'user_id' => $user->id,
            'notification_key' => 'email-layout-'.Str::uuid(),
            'type' => 'review_decision',
            'title' => 'Review approved: Sample App',
            'body' => 'Your review was approved.',
            'data' => ['app_name' => 'Sample App'],
        ]));

        app(NotificationTemplateService::class)->sendNotificationEmail($notification, $template);

        $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);

        $html = (string) $messages->first()->getOriginalMessage()->getHtmlBody();
        $this->assertStringContainsString('Body marker for '.$user->full_name.'.', $html);
        $this->assertStringContainsString('Standing platform prompt', $html);
        $this->assertStringContainsString('Layout footer marker.', $html);
        $this->assertStringContainsString('Review · Share · Earn', $html);
    }

    public function test_the_event_template_editor_previews_inside_the_shared_layout(): void
    {
        $template = $this->template([
            'act' => 'review_decision',
            'name' => 'App review decision',
            'subject' => 'Review update',
            'email_body' => '<p>Hello {{fullname}}.</p>',
        ]);

        $this->actingAs($this->admin(), 'admin')
            ->get(route('admin.notifications.templates.edit', $template->id))
            ->assertOk()
            ->assertSee('data-editor-preview', false)
            ->assertSee('shellOpen', false)
            ->assertSee('shellClose', false);
    }

    /** @param array<string, mixed> $overrides */
    private function formValues(array $overrides = []): array
    {
        return array_merge([
            'brand_name' => 'TLStore',
            'logo_url' => 'https://tlstore.org/images/logo.png',
            'tagline' => 'Review · Share · Earn',
            'header_background_color' => '#0b3d2c',
            'header_text_color' => '#eaf4ee',
            'accent_color' => '#21a976',
            'promo_enabled' => '1',
            'promo_eyebrow' => 'While you are here',
            'promo_title' => 'Review apps. Share ads. Earn rewards.',
            'promo_body' => 'New work is waiting in the app.',
            'promo_cta_label' => 'Open TLStore',
            'promo_cta_url' => 'https://tlstore.org',
            'show_social_links' => '1',
            'footer_note' => 'You receive this because you have an account.',
            'support_email' => 'support@tlstore.test',
            'footer_copyright' => '© {{year}} TLStore. All rights reserved.',
            'privacy_url' => 'https://tlstore.org/privacy',
            'terms_url' => 'https://tlstore.org/terms',
        ], $overrides);
    }

    /** @param array<string, mixed> $attributes */
    private function template(array $attributes): NotificationTemplate
    {
        return NotificationTemplate::query()->create(array_merge([
            'firebase_status' => false,
            'sms_status' => false,
            'shortcodes' => ['fullname' => 'Fullname'],
        ], $attributes));
    }

    private function seedSocialHandle(string $name, string $url): SocialHandle
    {
        return SocialHandle::query()->create([
            'handle_key' => Str::lower($name).'-'.Str::random(4),
            'name' => $name,
            'channel_url' => $url,
            'icon' => Str::lower($name),
            'reward_amount_minor' => 0,
            'currency' => 'USD',
            'is_active' => true,
            'sort_order' => 1,
        ]);
    }

    private function admin(): Admin
    {
        return Admin::query()->create([
            'full_name' => 'Layout Admin',
            'email' => 'layout-'.Str::lower(Str::random(6)).'@tlstore.test',
            'password' => 'StrongPassword!2345',
            'role' => 'super_admin',
            'status' => 'active',
        ]);
    }
}
