@extends('admin.layout')
@section('content')
<div class="eyebrow">Platform messages</div>
<div class="section-head">
    <div>
        <h2 class="page-title">Global email layout</h2>
        <p class="page-subtitle">Every notification email is an event template body inside this shared header, platform prompt and footer. Style it once here and all emails follow.</p>
    </div>
    <div class="row-actions">
        <a class="button secondary" href="{{ route('admin.notifications.index') }}">← Templates</a>
        <a class="button secondary" href="{{ $previewUrl }}" target="_blank" rel="noopener">Open preview</a>
    </div>
</div>

<div class="layout-grid">
    <form class="card" method="POST" action="{{ route('admin.notifications.email-template.update') }}">@csrf @method('PATCH')
        {{-- Kept in step with the event picker, so "Preview changes" shows the same body. --}}
        <input type="hidden" name="template" value="" data-preview-template-input>
        <div class="section-head"><div><h2>Header</h2><p class="muted" style="margin:4px 0 0">Shown above every email body. The logo sits on the header colour, so pick one the mark reads on.</p></div></div>
        <div class="form-grid">
            <div class="field"><label>Brand name</label><input class="input" name="brand_name" maxlength="60" required value="{{ old('brand_name', $layout['brand_name']) }}"><span class="field-help">Used in the document title, the logo's alt text, the footer and the “Sent by” line.</span></div>
            <div class="field"><label>Tagline</label><input class="input" name="tagline" maxlength="120" value="{{ old('tagline', $layout['tagline']) }}"><span class="field-help">Short line right of the logo, e.g. “Review · Share · Earn”.</span></div>
            <div class="field full"><label>Logo URL</label><input class="input" name="logo_url" maxlength="2048" value="{{ old('logo_url', $layout['logo_url']) }}" placeholder="{{ asset('images/logo.png') }}"><span class="field-help">Must be an absolute https URL – email clients cannot load relative paths. Leave blank to print the brand name as text instead. Default: <span class="mono">{{ asset('images/logo.png') }}</span></span></div>
            <div class="field"><label>Header colour</label><input class="input color-input" type="color" name="header_background_color" required value="{{ old('header_background_color', $layout['header_background_color']) }}"></div>
            <div class="field"><label>Header text colour</label><input class="input color-input" type="color" name="header_text_color" required value="{{ old('header_text_color', $layout['header_text_color']) }}"></div>
            <div class="field"><label>Accent colour</label><input class="input color-input" type="color" name="accent_color" required value="{{ old('accent_color', $layout['accent_color']) }}"><span class="field-help">The 4px rule under the header and the prompt's button.</span></div>
        </div>

        <div class="section-head" style="margin-top:22px"><div><h2>Platform prompt</h2><p class="muted" style="margin:4px 0 0">A standing invitation to use the platform, repeated under every message.</p></div><label class="checkline" style="padding:0"><input type="checkbox" name="promo_enabled" value="1" @checked(old('promo_enabled', $layout['promo_enabled']))> Show the prompt</label></div>
        <div class="form-grid">
            <div class="field"><label>Eyebrow</label><input class="input" name="promo_eyebrow" maxlength="60" value="{{ old('promo_eyebrow', $layout['promo_eyebrow']) }}"></div>
            <div class="field"><label>Button label</label><input class="input" name="promo_cta_label" maxlength="40" required value="{{ old('promo_cta_label', $layout['promo_cta_label']) }}"></div>
            <div class="field full"><label>Prompt title</label><input class="input" name="promo_title" maxlength="140" required value="{{ old('promo_title', $layout['promo_title']) }}"></div>
            <div class="field full"><label>Prompt text</label><textarea class="textarea" style="min-height:80px" name="promo_body" maxlength="500">{{ old('promo_body', $layout['promo_body']) }}</textarea></div>
            <div class="field full"><label>Button link</label><input class="input" name="promo_cta_url" maxlength="2048" value="{{ old('promo_cta_url', $layout['promo_cta_url']) }}" placeholder="{{ config('app.web_url') }}"><span class="field-help">http(s) only. Leave blank to hide the button.</span></div>
        </div>

        <div class="section-head" style="margin-top:22px"><div><h2>Footer</h2><p class="muted" style="margin:4px 0 0">Social handles, the reason for the email, support contact and legal links.</p></div></div>
        <div class="form-grid">
            <div class="field full"><label class="checkline"><input type="checkbox" name="show_social_links" value="1" @checked(old('show_social_links', $layout['show_social_links']))> Show the platform social handles</label><span class="field-help">Social links are displayed in their own row. Support lines and contact details appear in separate footer sections. They are pulled live from <a class="link" href="{{ route('admin.settings.index', ['tab' => 'general']) }}">Brand &amp; about page settings</a> ({{ count($socialHandles['social'] ?? []) }} social links; {{ count($socialHandles['support'] ?? []) }} support lines; {{ count($socialHandles['contact'] ?? []) }} contact details).</span></div>
            <div class="field full"><label>Why this email was sent</label><textarea class="textarea" style="min-height:70px" name="footer_note" maxlength="400">{{ old('footer_note', $layout['footer_note']) }}</textarea></div>
            <div class="field"><label>Support email</label><input class="input" type="email" name="support_email" maxlength="191" value="{{ old('support_email', $layout['support_email']) }}"><span class="field-help">Printed in the footer as a mailto link.</span></div>
            <div class="field"><label>Copyright line</label><input class="input" name="footer_copyright" maxlength="200" value="{{ old('footer_copyright', $layout['footer_copyright']) }}"></div>
            <div class="field"><label>Privacy policy URL</label><input class="input" name="privacy_url" maxlength="2048" value="{{ old('privacy_url', $layout['privacy_url']) }}" placeholder="{{ url('/privacy') }}"></div>
            <div class="field"><label>Terms URL</label><input class="input" name="terms_url" maxlength="2048" value="{{ old('terms_url', $layout['terms_url']) }}" placeholder="{{ url('/terms') }}"></div>
        </div>

        <div class="tokens">
            <strong>Available tokens</strong>
            <span class="mono">@{{ year }}</span>
            <span class="mono">@{{ brand_name }}</span>
            <span class="mono">@{{ support_email }}</span>
            <span class="mono">@{{ site_url }}</span>
            <span class="muted">Anywhere in the header, prompt or footer text.</span>
        </div>

        <div class="row-actions" style="margin-top:18px">
            <button class="button">Save layout</button>
            <button class="button secondary" formaction="{{ route('admin.notifications.email-template.preview-changes') }}" formmethod="post" formtarget="_blank">Preview changes</button>
            <a class="button secondary" href="{{ route('admin.notifications.index') }}">Cancel</a>
        </div>
    </form>

    <section class="card preview-card">
        <div class="section-head"><div><h2>Preview</h2><p class="muted" style="margin:4px 0 0">Rendered by the server, exactly as the recipient's client receives it. Saved values; use “Preview changes” for edits in progress.</p></div></div>
        <div class="field" style="margin-bottom:12px"><label>Event body</label>
            <select class="select" data-preview-template>
                <option value="">Sample notification body</option>
                @foreach($templates as $template)
                    <option value="{{ $template->id }}">{{ $template->name }} · {{ $template->act }}</option>
                @endforeach
            </select>
        </div>
        <iframe class="layout-preview" data-preview-frame src="{{ $previewUrl }}" title="Email layout preview" loading="lazy"></iframe>
    </section>
</div>

<style>
.layout-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(360px,1fr));gap:16px;align-items:start}
.preview-card{position:sticky;top:88px}
.layout-preview{width:100%;height:720px;border:1px solid var(--line);border-radius:12px;background:#eef3ef}
.color-input{height:38px;padding:3px;cursor:pointer}
.tokens{display:flex;flex-wrap:wrap;align-items:center;gap:8px;margin-top:18px;padding:12px 14px;border:1px dashed var(--line);border-radius:12px;font-size:11px;color:var(--muted)}
.tokens .mono{background:#f2f7f4;border:1px solid #dfe9e3;border-radius:6px;padding:2px 6px;color:#1d4b38}
</style>
<script>
(() => {
    const select = document.querySelector('[data-preview-template]');
    const frame = document.querySelector('[data-preview-frame]');
    const hidden = document.querySelector('[data-preview-template-input]');
    if (!select || !frame) return;
    const sync = () => {
        if (hidden) hidden.value = select.value;
        const url = new URL(frame.getAttribute('src'), window.location.origin);
        if (select.value) url.searchParams.set('template', select.value);
        else url.searchParams.delete('template');
        frame.setAttribute('src', url.toString());
    };
    select.addEventListener('change', sync);
    sync();
})();
</script>
@endsection
