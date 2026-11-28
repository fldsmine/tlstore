<?php

namespace App\Features\System\Http\Controllers\Web;

use App\Models\LegalDocument;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Public privacy policy (`/privacy`) and terms of service (`/terms`) pages.
 *
 * The copy is not hard-coded: it is whatever an administrator published in
 * `legal_documents`, which is also what the mobile app reads through
 * `GET /api/v1/legal/{slug}`. That keeps one source of truth for legal text —
 * publishing a new version in the console updates both surfaces.
 *
 * A slug that is not published (or does not exist) is a 404: the marketing page
 * should never present a document it cannot back with published content.
 */
final class LegalDocumentPageController
{
    /** Slugs the storefront is allowed to render. */
    private const SLUGS = ['privacy', 'terms'];

    public function show(string $slug): View
    {
        abort_unless(in_array($slug, self::SLUGS, true), 404);

        $document = LegalDocument::query()
            ->where('slug', $slug)
            ->where('is_published', true)
            ->firstOrFail();

        $sections = collect($document->sections ?? [])
            ->filter(fn ($section): bool => is_array($section))
            ->map(fn (array $section, int $index): array => [
                'id' => 'section-'.($index + 1),
                'number' => str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT),
                'heading' => trim((string) ($section['heading'] ?? '')),
                'body' => filled($section['body'] ?? null) ? trim((string) $section['body']) : null,
                'items' => collect($section['items'] ?? [])
                    ->filter(fn ($item): bool => is_string($item) && trim($item) !== '')
                    ->map(fn (string $item): string => trim($item))
                    ->values()
                    ->all(),
            ])
            ->filter(fn (array $section): bool => $section['heading'] !== '' || $section['body'] !== null || $section['items'] !== [])
            ->values()
            ->map(fn (array $section, int $index): array => array_merge($section, [
                'id' => 'section-'.($index + 1),
                'number' => str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT),
            ]));

        $description = $document->subtitle ?: $document->hero_text ?: null;

        return view('legal.show', [
            'appName' => (string) config('app.name', 'TLStore'),
            'webAppUrl' => rtrim((string) config('app.web_url'), '/'),
            'supportEmail' => (string) config('trustlens.support_email'),
            'document' => $document,
            'sections' => $sections,
            'description' => $description ? Str::limit(strip_tags($description), 155) : null,
        ]);
    }
}
