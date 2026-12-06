<?php

namespace App\Features\Notifications\Services;

use App\Models\SystemSetting;
use Illuminate\Support\Str;

/**
 * The one layout every transactional email is wrapped in.
 *
 * Only the `email_body` column of `notification_templates` is authored per
 * event; the header, the platform prompt and the footer are shared and stored in
 * a single `system_settings` row, so an administrator can restyle them from
 * `{admin_path}/notifications/email-template` without a deployment.
 *
 * The markup is deliberately table-based with inline styles: email clients drop
 * `<style>` blocks and modern layout in roughly that order.
 */
final class EmailLayout
{
    public const SETTING_KEY = 'notifications.email.layout';

    /** @var array<string, mixed>|null */
    private ?array $resolved = null;

    /**
     * Stored values merged over the shipped defaults, so a deployment that has
     * never opened the layout page still sends a complete, branded email.
     *
     * @return array<string, mixed>
     */
    public function values(): array
    {
        if ($this->resolved !== null) {
            return $this->resolved;
        }

        $stored = SystemSetting::query()->where('setting_key', self::SETTING_KEY)->first()?->value;

        return $this->resolved = $this->normalise(is_array($stored) ? $stored : []);
    }

    /**
     * Persist a partial set of fields (the admin form posts all of them).
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public function save(array $attributes, ?int $adminId = null): array
    {
        $values = $this->values();
        $values = array_merge($values, $this->normaliseAttributes($attributes, $values));

        SystemSetting::query()->updateOrCreate(
            ['setting_key' => self::SETTING_KEY],
            ['value' => $values, 'is_public' => false, 'updated_by_admin_id' => $adminId],
        );

        return $this->resolved = $values;
    }

    /** Drop the in-memory copy so the next read hits the database again. */
    public function refresh(): void
    {
        $this->resolved = null;
    }

    /** The complete document: header, event body, platform prompt and footer. */
    public function render(string $bodyHtml, string $preheader = ''): string
    {
        return $this->renderValues($this->values(), $bodyHtml, $preheader);
    }

    /**
     * Render with unsaved form values, so the console can preview edits before
     * committing them.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function renderWith(array $attributes, string $bodyHtml, string $preheader = ''): string
    {
        $values = $this->values();

        return $this->renderValues(array_merge($values, $this->normaliseAttributes($attributes, $values)), $bodyHtml, $preheader);
    }

    /**
     * The layout split around the body, so the template editor can preview one
     * event inside the real header and footer.
     *
     * @return array{open: string, close: string}
     */
    public function shell(): array
    {
        $values = $this->values();

        return [
            'open' => $this->open($values),
            'close' => $this->promo($values).$this->footer($values).$this->ending($values),
        ];
    }

    /** A representative body for the layout preview page. */
    public function sampleBody(): string
    {
        return '<h2 style="margin:0 0 12px;color:#0f3d2a;font-size:20px;line-height:1.3">Review approved: Sample App</h2>'
            .'<p style="margin:0 0 14px">Hello Taylor,</p>'
            .'<p style="margin:0 0 14px">Your review of <strong>Sample App</strong> was approved and the reward was added to your Review wallet.</p>'
            .'<p style="margin:0 0 14px">Reference: <strong>RV-10428</strong> · Amount: <strong>NGN 1,250.00</strong></p>'
            .'<p style="margin:0">Thanks,<br>'.e((string) $this->values()['brand_name']).'</p>';
    }

    /**
     * Sample shortcode values for previewing an event template body.
     *
     * @return array<string, string>
     */
    public function sampleContext(): array
    {
        return [
            'fullname' => 'Taylor Reviewer',
            'username' => 'taylor',
            'email' => 'taylor@example.com',
            'title' => 'A message from '.$this->values()['brand_name'],
            'body' => 'Your notification message appears here.',
            'message' => 'Your notification message appears here.',
            'site_name' => (string) $this->values()['brand_name'],
            'site_url' => (string) config('app.url', ''),
            'app_name' => 'Sample App',
            'ad_title' => 'Sample sponsored post',
            'status' => 'approved',
            'amount' => '1,250.00',
            'currency' => 'NGN',
            'plan_name' => 'Review Pro',
            'ends_at' => now()->addMonth()->toFormattedDateString(),
            'reference' => 'RV-10428',
            'code' => '123456',
            'ticket_number' => 'SUP-1042',
            'ticket_subject' => 'Top-up not credited',
            'reply' => 'We credited your wallet and closed the ticket.',
            'reason' => 'The screenshot did not match the review.',
        ];
    }

    /**
     * Platform social channels and contact details, sourced from the same
     * public About settings used by FrontendController::getContactInfo().
     *
     * @return array{social:list<array{label:string,url:string}>,support:list<array{label:string,url:string}>,contact:list<array{label:string,value:string,url:?string}>}
     */
    public function socialHandles(?string $fallbackEmail = null): array
    {
        $settings = SystemSetting::query()
            ->whereIn('setting_key', [
                'about.social_links',
                'about.supports_line',
                'about.contact_email',
                'about.contact_phone',
                'about.contact_address',
            ])
            ->pluck('value', 'setting_key');

        $socialLinks = $settings->get('about.social_links');
        $socialLinks = is_array($socialLinks) ? $socialLinks : [];
        $social = [];
        foreach ([
            'facebook' => 'Facebook',
            'twitter' => 'X',
            'instagram' => 'Instagram',
            'tiktok' => 'TikTok',
            'telegram' => 'Telegram',
        ] as $key => $label) {
            $url = $this->url($socialLinks[$key] ?? null);
            if ($url !== '') {
                $social[] = ['label' => $label, 'url' => $url];
            }
        }

        $supportLines = $settings->get('about.supports_line');
        $supportLines = is_array($supportLines) ? $supportLines : [];
        $support = [];
        foreach ($supportLines as $key => $value) {
            $url = $this->url($value);
            if ($url !== '') {
                $key = trim((string) $key);
                $label = preg_match('/^link(\d+)$/i', $key, $matches) === 1
                    ? 'Support line '.$matches[1]
                    : (Str::headline($key) ?: 'Support');
                $support[] = ['label' => $label, 'url' => $url];
            }
        }

        $contact = [];
        $email = trim((string) ($settings->get('about.contact_email') ?: $fallbackEmail ?: config('trustlens.support_email', '')));
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $contact[] = ['label' => 'Email', 'value' => $email, 'url' => 'mailto:'.$email];
        }

        $phone = trim((string) $settings->get('about.contact_phone', ''));
        if ($phone !== '') {
            $tel = preg_replace('/[^0-9+*#,;(). -]/', '', $phone) ?? '';
            $contact[] = ['label' => 'Phone', 'value' => $phone, 'url' => $tel === '' ? null : 'tel:'.$tel];
        }

        $address = trim((string) $settings->get('about.contact_address', ''));
        if ($address !== '') {
            $contact[] = ['label' => 'Address', 'value' => $address, 'url' => null];
        }

        return ['social' => $social, 'support' => $support, 'contact' => $contact];
    }

    /** @return array<string, mixed> */
    private function defaults(): array
    {
        $name = (string) config('app.name', 'TLStore');

        return [
            'brand_name' => $name,
            'logo_url' => asset('images/logo.png'),
            'tagline' => 'Review · Share · Earn',
            'header_background_color' => '#0b3d2c',
            'header_text_color' => '#eaf4ee',
            'accent_color' => '#21a976',
            'promo_enabled' => true,
            'promo_eyebrow' => 'While you are here',
            'promo_title' => 'Review apps. Share ads. Earn rewards.',
            'promo_body' => 'New review tasks and sponsored shares are waiting. Open '.$name.' to pick one up, and check your wallet for rewards that are already approved.',
            'promo_cta_label' => 'Open '.$name,
            'promo_cta_url' => (string) (config('app.web_url') ?: config('app.url', '')),
            'show_social_links' => true,
            'footer_note' => 'You are receiving this email because you have a '.$name.' account and notifications are switched on for this category.',
            'support_email' => (string) config('trustlens.support_email', ''),
            'footer_copyright' => '© {{year}} '.$name.'. All rights reserved.',
            'privacy_url' => url('/privacy'),
            'terms_url' => url('/terms'),
        ];
    }

    /**
     * Merge stored values over the defaults, keeping each field's type.
     *
     * @param  array<string, mixed>  $stored
     * @return array<string, mixed>
     */
    private function normalise(array $stored): array
    {
        $values = $this->defaults();

        foreach ($values as $key => $default) {
            if (! array_key_exists($key, $stored)) {
                continue;
            }

            $value = $stored[$key];
            $values[$key] = match (true) {
                is_bool($default) => filter_var($value, FILTER_VALIDATE_BOOLEAN),
                ! is_string($value) => $default,
                str_ends_with($key, '_color') => $this->colour($value, (string) $default),
                str_ends_with($key, '_url') => $this->url($value),
                $key === 'support_email' => mb_substr(trim($value), 0, 191),
                default => mb_substr(trim($value), 0, 500),
            };
        }

        return $values;
    }

    /**
     * Sanitise incoming form values against the current ones.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function normaliseAttributes(array $attributes, array $values): array
    {
        $clean = [];

        foreach ($values as $key => $current) {
            if (! array_key_exists($key, $attributes)) {
                continue;
            }

            $incoming = $attributes[$key];
            $clean[$key] = match (true) {
                is_bool($current) => filter_var($incoming, FILTER_VALIDATE_BOOLEAN),
                str_ends_with($key, '_color') => $this->colour($incoming, (string) $current),
                str_ends_with($key, '_url') => $this->url($incoming),
                $key === 'support_email' => mb_substr(trim((string) $incoming), 0, 191),
                default => mb_substr(trim((string) $incoming), 0, 500),
            };
        }

        return $clean;
    }

    /** @param array<string, mixed> $values */
    private function renderValues(array $values, string $bodyHtml, string $preheader = ''): string
    {
        return $this->open($values, $preheader)
            // The event body is one row of the card table, so clients that strip
            // stray children of <table> keep it.
            .'<tr><td class="tl-pad tl-body" style="padding:30px 28px 6px;color:#132d23;font:15px/1.65 \'Segoe UI\',Roboto,Helvetica,Arial,sans-serif">'.$bodyHtml.'</td></tr>'
            .$this->promo($values)
            .$this->footer($values)
            .$this->ending($values);
    }

    /** @param array<string, mixed> $values */
    private function open(array $values, string $preheader = ''): string
    {
        $brand = e((string) $values['brand_name']);
        $logo = $this->url($values['logo_url']);
        $tagline = e($this->tokens((string) $values['tagline'], $values));
        $background = e($this->colour($values['header_background_color'], '#0b3d2c'));
        $text = e($this->colour($values['header_text_color'], '#eaf4ee'));
        $accent = e($this->colour($values['accent_color'], '#21a976'));

        $logoCell = $logo === ''
            ? '<div style="font-size:22px;font-weight:900;letter-spacing:-.4px;color:'.$text.'">'.$brand.'</div>'
            : '<img src="'.e($logo).'" alt="'.$brand.'" width="176" style="display:block;border:0;outline:none;text-decoration:none;max-width:176px;height:auto">';

        return '<!doctype html>'
            .'<html lang="en" xmlns="http://www.w3.org/1999/xhtml">'
            .'<head>'
            .'<meta charset="utf-8">'
            .'<meta name="viewport" content="width=device-width,initial-scale=1">'
            .'<meta name="x-apple-disable-message-reformatting">'
            .'<meta name="color-scheme" content="light">'
            .'<title>'.$brand.'</title>'
            .'<style>'
            .'.tl-body h1,.tl-body h2,.tl-body h3{margin:0 0 12px;color:#0f3d2a;line-height:1.3}'
            .'.tl-body p{margin:0 0 14px}'
            .'.tl-body a{color:#08734f;text-decoration:underline}'
            .'.tl-body ul,.tl-body ol{margin:0 0 14px;padding-left:22px}'
            .'.tl-body li{margin:0 0 6px}'
            .'.tl-body blockquote{margin:0 0 14px;padding:10px 14px;border-left:3px solid #21a976;background:#f4f9f6;color:#3a4a42}'
            .'.tl-body img{max-width:100%;height:auto}'
            .'@media only screen and (max-width:620px){.tl-pad{padding-left:18px !important;padding-right:18px !important}}'
            .'</style>'
            .'</head>'
            .'<body style="margin:0;padding:0;background:#eef3ef;-webkit-text-size-adjust:100%;-ms-text-size-adjust:100%">'
            .($preheader === '' ? '' : '<div style="display:none;max-height:0;overflow:hidden;opacity:0;color:transparent">'.e($preheader).'</div>')
            .'<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#eef3ef">'
            .'<tr><td align="center" style="padding:26px 12px">'
            .'<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" class="tl-card" style="max-width:620px;width:100%;background:#ffffff;border:1px solid #dbe6df;border-radius:18px;overflow:hidden;font-family:\'Segoe UI\',Roboto,Helvetica,Arial,sans-serif">'
            // Header: brand mark, name and tagline on the platform colour.
            .'<tr><td class="tl-pad" style="background:'.$background.';padding:26px 28px 24px">'
            .'<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr>'
            .'<td style="vertical-align:middle">'.$logoCell.'</td>'
            .'<td align="right" style="vertical-align:middle;color:'.$text.';font-size:10px;font-weight:800;letter-spacing:1.4px;text-transform:uppercase">'.$tagline.'</td>'
            .'</tr></table>'
            .'</td></tr>'
            .'<tr><td style="height:4px;line-height:4px;font-size:0;background:'.$accent.'">&nbsp;</td></tr>';
    }

    /** @param array<string, mixed> $values */
    private function promo(array $values): string
    {
        if (! $values['promo_enabled']) {
            return '';
        }

        $eyebrow = e($this->tokens((string) $values['promo_eyebrow'], $values));
        $title = e($this->tokens((string) $values['promo_title'], $values));
        $body = e($this->tokens((string) $values['promo_body'], $values));
        $label = e($this->tokens((string) $values['promo_cta_label'], $values));
        $url = $this->url($values['promo_cta_url']);
        $accent = e($this->colour($values['accent_color'], '#21a976'));

        $button = $url === '' ? '' : '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:16px 0 0">'
            .'<tr><td style="border-radius:10px;background:'.$accent.'">'
            .'<a href="'.e($url).'" style="display:inline-block;padding:12px 22px;border-radius:10px;color:#ffffff;font-size:13px;font-weight:800;text-decoration:none">'.$label.'</a>'
            .'</td></tr></table>';

        return '<tr><td class="tl-pad" style="padding:8px 28px 28px">'
            .'<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#f2f8f4;border:1px solid #dce9e1;border-radius:14px">'
            .'<tr><td style="padding:20px 22px 22px">'
            .($eyebrow === '' ? '' : '<div style="font-size:10px;font-weight:800;letter-spacing:1.4px;text-transform:uppercase;color:#08734f">'.$eyebrow.'</div>')
            .'<div style="margin:6px 0 0;font-size:17px;font-weight:800;line-height:1.35;color:#10362a">'.$title.'</div>'
            .($body === '' ? '' : '<div style="margin:8px 0 0;font-size:13px;line-height:1.65;color:#3d5349">'.$body.'</div>')
            .$button
            .'</td></tr></table>'
            .'</td></tr>';
    }

    /** @param array<string, mixed> $values */
    private function footer(array $values): string
    {
        $brand = e((string) $values['brand_name']);
        $note = e($this->tokens((string) $values['footer_note'], $values));
        $copyright = e($this->tokens((string) $values['footer_copyright'], $values));
        $links = [];
        foreach ([['Privacy policy', (string) $values['privacy_url']], ['Terms', (string) $values['terms_url']]] as [$text, $url]) {
            $url = $this->url($url);
            if ($url !== '') {
                $links[] = '<a href="'.e($url).'" style="color:#9fd0b5;text-decoration:underline">'.e($text).'</a>';
            }
        }
        $platformInfo = $this->socialHandles((string) $values['support_email']);
        $social = '';
        if ($values['show_social_links']) {
            foreach ($platformInfo['social'] as $handle) {
                $url = $handle['url'];
                if ($url === '') {
                    continue;
                }
                $social .= '<td style="padding:0 6px 6px 0">'
                    .'<a href="'.e($url).'" style="display:inline-block;padding:7px 13px;border-radius:999px;background:#14503a;border:1px solid #1f6349;color:#eaf4ee;font-size:11px;font-weight:700;text-decoration:none">'.e($handle['label']).'</a>'
                    .'</td>';
            }
        }
        if ($social !== '') {
            $social = '<div style="font-size:10px;font-weight:800;letter-spacing:1.3px;text-transform:uppercase;color:#7fae95;margin:0 0 10px">Follow '.$brand.'</div>'
                .'<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 16px"><tr>'.$social.'</tr></table>';
        }

        $support = '';
        foreach ($platformInfo['support'] as $link) {
            $support .= '<td style="padding:0 8px 8px 0">'
                .'<a href="'.e($link['url']).'" style="display:inline-block;padding:7px 13px;border-radius:8px;background:#123f2f;border:1px solid #1f6349;color:#eaf4ee;font-size:11px;font-weight:700;text-decoration:underline">'.e($link['label']).'</a>'
                .'</td>';
        }
        if ($support !== '') {
            $support = '<div style="font-size:10px;font-weight:800;letter-spacing:1.3px;text-transform:uppercase;color:#7fae95;margin:0 0 8px">Contact support</div>'
                .'<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 12px"><tr>'.$support.'</tr></table>';
        }

        $contact = '';
        foreach ($platformInfo['contact'] as $detail) {
            $value = e($detail['value']);
            $url = $detail['url'];
            $display = $url === null
                ? $value
                : '<a href="'.e($url).'" style="color:#bcd6c6;text-decoration:underline">'.$value.'</a>';
            $contact .= '<span style="display:inline-block;margin:0 14px 6px 0"><strong style="color:#eaf4ee">'.e($detail['label']).':</strong> '.$display.'</span>';
        }
        if ($contact !== '') {
            $contact = '<div style="margin:0 0 12px">'.$contact.'</div>';
        }

        return '<tr><td class="tl-pad" style="background:#0b3d2c;padding:24px 28px 26px;color:#bcd6c6;font-size:12px;line-height:1.7">'
            .$social
            .$support
            .$contact
            .($note === '' ? '' : '<div style="margin:0 0 12px">'.$note.'</div>')
            .($links === [] ? '' : '<div style="margin:0 0 12px">'.implode(' · ', $links).'</div>')
            .'<div style="color:#8fb8a2;font-size:11px">'.$copyright.'</div>'
            .'</td></tr>';
    }

    /** @param array<string, mixed> $values */
    private function ending(array $values): string
    {
        $brand = e((string) $values['brand_name']);
        $site = $this->url((string) config('app.url', ''));

        return '</table>'
            .'<div style="max-width:620px;margin:14px auto 0;color:#7d8f85;font-size:11px;line-height:1.6;text-align:center">'
            .'Sent by '.$brand.($site === '' ? '' : ' · <a href="'.e($site).'" style="color:#7d8f85;text-decoration:underline">'.e($site).'</a>')
            .'</div>'
            .'</td></tr></table></body></html>';
    }

    /** @param array<string, mixed> $values */
    private function tokens(string $text, array $values): string
    {
        return str_replace(
            ['{{year}}', '{year}', '{{brand_name}}', '{brand_name}', '{{support_email}}', '{{site_url}}'],
            [date('Y'), date('Y'), (string) $values['brand_name'], (string) $values['brand_name'], (string) $values['support_email'], (string) config('app.url', '')],
            $text,
        );
    }

    private function colour(mixed $value, string $fallback): string
    {
        $value = is_string($value) ? trim($value) : '';

        return preg_match('/^#[0-9a-fA-F]{6}$/', $value) === 1 ? $value : $fallback;
    }

    /** Only http(s) and mailto links survive, so a bad field never breaks a send. */
    private function url(mixed $value): string
    {
        $value = is_string($value) ? trim($value) : '';
        // A bare scheme ("mailto:") is not a link, and javascript:/data: never are.
        if (preg_match('~^(https?://|mailto:)\S~i', $value) !== 1) {
            return '';
        }

        return mb_substr($value, 0, 2048);
    }
}
