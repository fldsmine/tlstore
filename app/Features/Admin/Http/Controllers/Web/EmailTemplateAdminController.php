<?php

namespace App\Features\Admin\Http\Controllers\Web;

use App\Features\Admin\Support\AdminPermissions;
use App\Features\Notifications\Services\EmailLayout;
use App\Features\Notifications\Services\NotificationTemplateService;
use App\Models\AuditLog;
use App\Models\NotificationTemplate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Editor for the shared email layout: the header (brand mark + platform
 * colours), the prompt that every email carries, and the footer with the
 * platform's social handles.
 *
 * Only `notification_templates.email_body` is authored per event; this page
 * styles the chrome around it.
 */
final class EmailTemplateAdminController
{
    private const RULES = [
        'brand_name' => ['required', 'string', 'max:60'],
        'logo_url' => ['nullable', 'string', 'max:2048'],
        'tagline' => ['nullable', 'string', 'max:120'],
        'header_background_color' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
        'header_text_color' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
        'accent_color' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
        'promo_eyebrow' => ['nullable', 'string', 'max:60'],
        'promo_title' => ['required', 'string', 'max:140'],
        'promo_body' => ['nullable', 'string', 'max:500'],
        'promo_cta_label' => ['required', 'string', 'max:40'],
        'promo_cta_url' => ['nullable', 'url:http,https', 'max:2048'],
        'footer_note' => ['nullable', 'string', 'max:400'],
        'support_email' => ['nullable', 'email:rfc', 'max:191'],
        'footer_copyright' => ['nullable', 'string', 'max:200'],
        'privacy_url' => ['nullable', 'url:http,https', 'max:2048'],
        'terms_url' => ['nullable', 'url:http,https', 'max:2048'],
    ];

    public function index(EmailLayout $layout): View
    {
        $this->authorizeAccess();

        return view('admin.notifications.email-template', [
            'title' => 'Global email layout',
            'layout' => $layout->values(),
            'templates' => NotificationTemplate::query()->orderBy('name')->get(['id', 'name', 'act']),
            'previewUrl' => route('admin.notifications.email-template.preview'),
            'socialHandles' => $layout->socialHandles(),
        ]);
    }

    public function update(Request $request, EmailLayout $layout): RedirectResponse
    {
        $this->authorizeAccess();
        $data = $this->validated($request);

        $before = $layout->values();
        $after = $layout->save($data, Auth::guard('admin')->id());

        AuditLog::query()->create([
            'audit_key' => (string) Str::uuid(),
            'actor_admin_id' => Auth::guard('admin')->id(),
            'action' => 'email_layout.updated',
            'entity_type' => 'SystemSetting',
            'entity_id' => EmailLayout::SETTING_KEY,
            'before_values' => $before,
            'after_values' => $after,
            'created_at' => now(),
        ]);

        return redirect()
            ->route('admin.notifications.email-template')
            ->with('success', 'Email layout saved. Every notification email now uses this header, prompt and footer.');
    }

    /** Preview the saved layout, optionally with one event template's body. */
    public function preview(Request $request, EmailLayout $layout, NotificationTemplateService $templates): Response
    {
        $this->authorizeAccess();

        return $this->previewResponse(
            $layout,
            $this->previewBody($request, $layout, $templates),
            $this->previewSubject($request),
        );
    }

    /**
     * Preview unsaved form values. The layout form spoofs PATCH, so this route
     * accepts both verbs for the "Preview changes" button.
     */
    public function previewChanges(Request $request, EmailLayout $layout, NotificationTemplateService $templates): Response
    {
        $this->authorizeAccess();
        $data = $this->validated($request);

        return $this->previewResponse(
            $layout,
            $this->previewBody($request, $layout, $templates),
            $this->previewSubject($request),
            $data,
        );
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        $data = $request->validate(self::RULES);
        $data['promo_enabled'] = $request->boolean('promo_enabled');
        $data['show_social_links'] = $request->boolean('show_social_links');

        return $data;
    }

    /** @param array<string, mixed>|null $unsaved */
    private function previewResponse(EmailLayout $layout, string $body, string $preheader, ?array $unsaved = null): Response
    {
        $html = $unsaved === null
            ? $layout->render($body, $preheader)
            : $layout->renderWith($unsaved, $body, $preheader);

        return response($html, 200, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
            // The preview is rendered inside the console's iframe.
            'X-Frame-Options' => 'SAMEORIGIN',
        ]);
    }

    private function previewBody(Request $request, EmailLayout $layout, NotificationTemplateService $templates): string
    {
        $template = NotificationTemplate::query()->find($request->integer('template'));
        if ($template === null) {
            return $layout->sampleBody();
        }

        $body = trim((string) $template->email_body);

        return $body === ''
            ? '<p style="margin:0 0 14px">'.e($template->name).' has no email body yet.</p>'
            : $templates->render($body, $layout->sampleContext());
    }

    private function previewSubject(Request $request): string
    {
        $template = NotificationTemplate::query()->find($request->integer('template'));

        return (string) ($template?->subject ?: $request->input('subject', 'A message from '.config('app.name')));
    }

    private function authorizeAccess(): void
    {
        abort_unless(AdminPermissions::allows(Auth::guard('admin')->user()?->role, 'notifications'), 403);
    }
}
