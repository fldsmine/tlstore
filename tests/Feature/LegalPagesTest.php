<?php

namespace Tests\Feature;

use App\Models\LegalDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The public legal pages (`/privacy`, `/terms`) rendered from `legal_documents`.
 *
 * These pages share their content with the mobile app (`GET /api/v1/legal/{slug}`),
 * so the tests pin three things: the published document is what gets shown, an
 * unpublished or missing document is a hard 404 rather than an empty page, and
 * the storefront links to these routes instead of the Flutter web app.
 */
class LegalPagesTest extends TestCase
{
    use RefreshDatabase;

    private function document(string $slug, array $overrides = []): LegalDocument
    {
        return LegalDocument::create(array_merge([
            'slug' => $slug,
            'title' => $slug === 'privacy' ? 'Privacy, in plain language' : 'Clear rules. Honest participation.',
            'eyebrow' => $slug === 'privacy' ? 'Privacy & trust' : 'Terms of participation',
            'subtitle' => $slug === 'privacy' ? 'What we collect and why.' : 'How to take part fairly.',
            'hero_text' => $slug === 'privacy' ? 'Your information helps us run your account.' : 'Use the service responsibly.',
            'version' => '2.1',
            'last_updated' => '2026-11-02',
            'is_published' => true,
            'sections' => [
                [
                    'heading' => $slug === 'privacy' ? 'Information you provide' : 'Your account',
                    'body' => 'We process the details you submit when you create an account.',
                ],
                [
                    'heading' => $slug === 'privacy' ? 'How information is used' : 'Campaign participation',
                    'items' => [
                        'Create and secure your account.',
                        'Review task evidence and manage rewards.',
                    ],
                ],
            ],
        ], $overrides));
    }

    public function test_the_privacy_policy_renders_the_published_document(): void
    {
        $this->document('privacy');

        $response = $this->get('/privacy');

        $response->assertOk()
            ->assertSee('Privacy policy — '.config('app.name'), false)
            ->assertSee('Privacy, in plain language', false)
            ->assertSee('Privacy &amp; trust', false)
            ->assertSee('What we collect and why.', false)
            ->assertSee('Your information helps us run your account.', false)
            ->assertSee('Version', false)
            ->assertSee('2.1', false)
            ->assertSee('2 November 2026', false)
            ->assertSee('Information you provide', false)
            ->assertSee('We process the details you submit when you create an account.', false)
            ->assertSee('Review task evidence and manage rewards.', false)
            // Section anchors, table of contents entries and the print action.
            ->assertSee('id="section-1"', false)
            ->assertSee('href="#section-2"', false)
            ->assertSee('data-toc-link', false)
            ->assertSee('window.print()', false);
    }

    public function test_each_slug_renders_its_own_content_and_links_to_the_other_document(): void
    {
        $this->document('privacy');
        $this->document('terms');

        $this->get('/terms')
            ->assertOk()
            ->assertSee('Terms of service — '.config('app.name'), false)
            ->assertSee('Clear rules. Honest participation.', false)
            ->assertSee('Your account', false)
            ->assertSee('Campaign participation', false)
            ->assertSee('Create and secure your account.', false)
            // Terms must not leak the privacy copy, and must offer the sibling page.
            ->assertDontSee('Information you provide', false)
            ->assertSee(route('legal.privacy'), false);

        $this->get('/privacy')
            ->assertOk()
            ->assertDontSee('Campaign participation', false)
            ->assertSee(route('legal.terms'), false);
    }

    public function test_unpublished_documents_are_not_reachable(): void
    {
        $this->document('privacy', ['is_published' => false]);

        $this->get('/privacy')->assertNotFound();
    }

    public function test_a_document_that_was_never_created_is_not_reachable(): void
    {
        $this->get('/privacy')->assertNotFound();
        $this->get('/terms')->assertNotFound();
    }

    public function test_only_the_two_supported_slugs_exist_on_the_storefront(): void
    {
        $this->document('privacy');
        LegalDocument::create([
            'slug' => 'cookies',
            'title' => 'Cookie policy',
            'sections' => [['heading' => 'Cookies', 'body' => 'We use a session cookie.']],
            'is_published' => true,
        ]);

        $this->get('/cookies')->assertNotFound();
        $this->get('/legal/privacy')->assertNotFound();
    }

    public function test_a_document_published_without_sections_renders_a_graceful_empty_state(): void
    {
        $this->document('terms', ['sections' => []]);

        $this->get('/terms')
            ->assertOk()
            ->assertSee('Clear rules. Honest participation.', false)
            ->assertSee('This document is published without sections yet.', false)
            ->assertSee('Sections are being finalised.', false);
    }

    public function test_a_section_may_carry_a_body_items_or_both(): void
    {
        $this->document('privacy', [
            'sections' => [
                ['heading' => 'Body only', 'body' => 'A paragraph of policy text.'],
                ['heading' => 'Items only', 'items' => ['First item.', 'Second item.']],
                ['heading' => 'Both', 'body' => 'Intro line.', 'items' => ['Nested point.']],
                ['body' => 'Heading-less section still renders its body.'],
                ['heading' => 'Heading-only section', 'body' => '', 'items' => []],
                ['heading' => '', 'body' => '', 'items' => []],
            ],
        ]);

        $this->get('/privacy')
            ->assertOk()
            ->assertSee('Body only', false)
            ->assertSee('A paragraph of policy text.', false)
            ->assertSee('First item.', false)
            ->assertSee('Nested point.', false)
            ->assertSee('Heading-less section still renders its body.', false)
            ->assertSee('Section 04', false)
            ->assertSee('Heading-only section', false)
            // A section with nothing in it is dropped from the page and the table of contents.
            ->assertDontSee('section-6', false);
    }

    public function test_the_same_row_feeds_the_mobile_api(): void
    {
        $this->document('privacy');

        $this->getJson('/api/v1/legal/privacy')
            ->assertOk()
            ->assertJsonPath('data.slug', 'privacy')
            ->assertJsonPath('data.version', '2.1')
            ->assertJsonPath('data.sections.0.heading', 'Information you provide')
            ->assertJsonPath('data.sections.1.items.0', 'Create and secure your account.');
    }

    public function test_the_storefront_links_to_the_local_legal_pages(): void
    {
        $webAppUrl = rtrim((string) config('app.web_url'), '/');

        $this->get('/')
            ->assertOk()
            ->assertSee(route('legal.privacy'), false)
            ->assertSee(route('legal.terms'), false)
            ->assertDontSee($webAppUrl.'/privacy', false)
            ->assertDontSee($webAppUrl.'/terms', false);

        $this->get('/contact')
            ->assertOk()
            ->assertSee(route('legal.privacy'), false)
            ->assertSee(route('legal.terms'), false)
            ->assertSee(route('contact.store'), false);
    }
}
