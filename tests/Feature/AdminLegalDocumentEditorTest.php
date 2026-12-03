<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\LegalDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The module editor for Privacy & terms
 * (`/admin/modules/legal-documents/{id}/edit`).
 *
 * `legal_documents.sections` — the numbered blocks `/privacy`, `/terms` and
 * `GET /api/v1/legal/{slug}` render — used to be a raw JSON textarea. It is now
 * a repeatable editor: one row per section with a heading, a body and optional
 * bullets, plus add / remove / move controls. These tests pin the contract:
 *
 *  1. the page renders the structured controls and no JSON textarea,
 *  2. saving round-trips heading / body / bullets in the order the rows are in,
 *  3. blank rows are dropped, removing every row clears the column, and keys the
 *     editor does not model survive a save,
 *  4. the stored payload is still exactly what the public pages and the API read.
 */
class AdminLegalDocumentEditorTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_edit_page_shows_a_section_editor_instead_of_raw_json(): void
    {
        $document = $this->document();

        $response = $this->actingAs($this->admin('content_admin'), 'admin')
            ->get(route('admin.modules.edit', ['legal-documents', $document->id]));

        $response->assertOk()
            // Structured controls, one row per stored section.
            ->assertSee('data-sections-editor', false)
            ->assertSee('data-field-name="sections"', false)
            ->assertSee('name="sections[0][heading]"', false)
            ->assertSee('name="sections[0][body]"', false)
            ->assertSee('name="sections[1][items]"', false)
            ->assertSee('data-sections-add', false)
            ->assertSee('+ Add section', false)
            ->assertSee('data-section-remove', false)
            ->assertSee('data-section-move="up"', false)
            ->assertSee('data-section-move="down"', false)
            ->assertSee('data-sections-template', false)
            // The rows carry the stored copy, ready to edit.
            ->assertSee('Information you provide', false)
            ->assertSee('Create and secure your account.', false)
            ->assertSee('Review task evidence and manage rewards.', false)
            // …and it is no longer a JSON textarea.
            ->assertDontSee('Sections (JSON)', false)
            ->assertDontSee('Enter valid JSON, for example', false)
            ->assertDontSee('&quot;heading&quot;:', false)
            // The banner links to the page this document publishes.
            ->assertSee(route('legal.privacy'), false);
    }

    public function test_the_create_page_starts_with_an_empty_editor(): void
    {
        $this->actingAs($this->admin('admin'), 'admin')
            ->get(route('admin.modules.create', 'legal-documents'))
            ->assertOk()
            ->assertSee('data-sections-editor', false)
            ->assertSee('data-sections-add', false)
            ->assertSee('No sections yet.', false)
            ->assertDontSee('name="sections[0][heading]"', false);
    }

    public function test_saving_the_editor_round_trips_sections_in_row_order(): void
    {
        $document = $this->document();

        $this->actingAs($this->admin('content_admin'), 'admin')
            ->patch(route('admin.modules.update', ['legal-documents', $document->id]), [
                'slug' => 'privacy',
                'title' => 'Privacy, in plain language',
                'version' => '2.2',
                'is_published' => '1',
                'sections' => [
                    // A row the admin added and left blank is not stored.
                    ['heading' => '', 'body' => '', 'items' => ''],
                    // Bullets are typed one per line.
                    [
                        'heading' => 'Keeping your account safe',
                        'body' => 'We watch sign-ins for unusual activity.',
                        'items' => "Use a unique password.\n\n  Report anything suspicious.  \n",
                    ],
                    // Body and bullets are both optional.
                    ['heading' => 'Contact us', 'body' => 'Ask support for a copy of your data.', 'items' => ''],
                ],
            ])
            ->assertRedirect(route('admin.modules.index', 'legal-documents'))
            ->assertSessionHasNoErrors();

        $document->refresh();

        $this->assertSame([
            [
                'heading' => 'Keeping your account safe',
                'body' => 'We watch sign-ins for unusual activity.',
                'items' => ['Use a unique password.', 'Report anything suspicious.'],
            ],
            [
                'heading' => 'Contact us',
                'body' => 'Ask support for a copy of your data.',
            ],
        ], $document->sections);
        $this->assertSame('2.2', $document->version);
        $this->assertTrue((bool) $document->is_published);

        // The change is audited like any other module write.
        $audit = AuditLog::query()->where('action', 'admin.record_updated')->firstOrFail();
        $this->assertSame('LegalDocument', $audit->entity_type);
        $this->assertSame((string) $document->id, (string) $audit->entity_id);

        // And the public page renders the new copy, still numbered in order.
        $this->get('/privacy')
            ->assertOk()
            ->assertSee('Keeping your account safe', false)
            ->assertSee('Report anything suspicious.', false)
            ->assertSee('id="section-2"', false)
            ->assertSee('Contact us', false);
    }

    public function test_sections_can_be_reordered_removed_and_cleared(): void
    {
        $document = $this->document();
        $admin = $this->admin('admin');

        // Move the second stored section above the first.
        $this->actingAs($admin, 'admin')
            ->patch(route('admin.modules.update', ['legal-documents', $document->id]), [
                'slug' => 'privacy',
                'title' => $document->title,
                'is_published' => '1',
                'sections' => [
                    ['heading' => 'How information is used', 'body' => '', 'items' => "Review task evidence and manage rewards.\nCreate and secure your account."],
                    ['heading' => 'Information you provide', 'body' => 'We process the details you submit when you create an account.', 'items' => ''],
                ],
            ])
            ->assertRedirect(route('admin.modules.index', 'legal-documents'));

        $this->assertSame(
            ['How information is used', 'Information you provide'],
            array_column($document->refresh()->sections, 'heading'),
        );
        $this->assertSame(
            ['Review task evidence and manage rewards.', 'Create and secure your account.'],
            $document->sections[0]['items'],
        );

        // "Remove" then save with no rows left: the column is emptied, not kept.
        $this->actingAs($admin, 'admin')
            ->patch(route('admin.modules.update', ['legal-documents', $document->id]), [
                'slug' => 'privacy',
                'title' => $document->title,
                'is_published' => '1',
            ])
            ->assertRedirect(route('admin.modules.index', 'legal-documents'));

        $this->assertSame([], $document->refresh()->sections);

        $this->get('/privacy')
            ->assertOk()
            ->assertSee('This document is published without sections yet.', false);
    }

    public function test_a_section_can_keep_keys_the_editor_does_not_model(): void
    {
        $document = $this->document([
            'sections' => [[
                'heading' => 'Information you provide',
                'body' => 'We process the details you submit when you create an account.',
                // Something a future release (or a hand edit) added; the editor
                // carries it in a hidden field so saving cannot drop it.
                'anchor' => 'information-you-provide',
                'footnote' => ['text' => 'Reviewed yearly.'],
            ]],
        ]);

        $this->actingAs($this->admin('admin'), 'admin')
            ->get(route('admin.modules.edit', ['legal-documents', $document->id]))
            ->assertOk()
            ->assertSee('name="sections[0][extra]"', false)
            ->assertSee('information-you-provide', false);

        $this->patch(route('admin.modules.update', ['legal-documents', $document->id]), [
            'slug' => 'privacy',
            'title' => $document->title,
            'is_published' => '1',
            'sections' => [[
                'heading' => 'Information we collect',
                'body' => 'We process the details you submit when you create an account.',
                'items' => '',
                'extra' => json_encode([
                    'anchor' => 'information-you-provide',
                    'footnote' => ['text' => 'Reviewed yearly.'],
                ]),
            ]],
        ])->assertRedirect(route('admin.modules.index', 'legal-documents'));

        $section = $document->refresh()->sections[0];

        $this->assertSame('Information we collect', $section['heading']);
        $this->assertSame('information-you-provide', $section['anchor']);
        $this->assertSame(['text' => 'Reviewed yearly.'], $section['footnote']);
    }

    public function test_sections_are_validated_before_they_are_stored(): void
    {
        $document = $this->document();

        $this->actingAs($this->admin('admin'), 'admin')
            ->from(route('admin.modules.edit', ['legal-documents', $document->id]))
            ->patch(route('admin.modules.update', ['legal-documents', $document->id]), [
                'slug' => 'privacy',
                'title' => $document->title,
                'is_published' => '1',
                'sections' => [[
                    'heading' => str_repeat('a', 201),
                    'body' => '',
                    'items' => '',
                ]],
            ])
            ->assertSessionHasErrors('sections.0.heading')
            ->assertRedirect(route('admin.modules.edit', ['legal-documents', $document->id]));

        // A row that is not a list of fields is rejected outright.
        $this->actingAs($this->admin('admin'), 'admin')
            ->patch(route('admin.modules.update', ['legal-documents', $document->id]), [
                'slug' => 'privacy',
                'title' => $document->title,
                'is_published' => '1',
                'sections' => ['not-a-row'],
            ])
            ->assertSessionHasErrors('sections.0');

        // Nothing was written over the stored document.
        $this->assertSame($this->privacySections(), $document->refresh()->sections);
    }

    public function test_only_roles_with_module_permission_can_open_the_editor(): void
    {
        $document = $this->document();

        $this->actingAs($this->admin('moderator'), 'admin')
            ->get(route('admin.modules.edit', ['legal-documents', $document->id]))
            ->assertForbidden();

        $this->actingAs($this->admin('content_admin'), 'admin')
            ->get(route('admin.modules.edit', ['legal-documents', $document->id]))
            ->assertOk();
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

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function document(array $overrides = []): LegalDocument
    {
        return LegalDocument::query()->create(array_merge([
            'slug' => 'privacy',
            'title' => 'Privacy, in plain language',
            'eyebrow' => 'Privacy & trust',
            'subtitle' => 'What we collect and why.',
            'hero_text' => 'Your information helps us run your account.',
            'version' => '2.1',
            'last_updated' => '2026-11-02',
            'is_published' => true,
            'sections' => $this->privacySections(),
        ], $overrides));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function privacySections(): array
    {
        return [
            [
                'heading' => 'Information you provide',
                'body' => 'We process the details you submit when you create an account.',
            ],
            [
                'heading' => 'How information is used',
                'items' => [
                    'Create and secure your account.',
                    'Review task evidence and manage rewards.',
                ],
            ],
        ];
    }
}
