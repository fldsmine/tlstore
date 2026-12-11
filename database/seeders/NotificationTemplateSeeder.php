<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class NotificationTemplateSeeder extends Seeder
{
    public function run(): void
    {
        $now = now();
        $rows = array_map(static fn (array $row): array => [...$row, 'created_at' => $now, 'updated_at' => $now], $this->templates());
        DB::table('notification_templates')->insertOrIgnore($rows);
    }

    /** @return list<array<string,mixed>> */
    private function templates(): array
    {
        $rows = [
            // Onboarding: the first two emails a new member sees. `email_body`
            // is the designed HTML, `firebase_body` doubles as the plain-text
            // push copy.
            ['welcome', 'Welcome message', 'Welcome to {{site_name}}, {{fullname}}', $this->welcomeBody(), 'Welcome to {{site_name}}, {{fullname}}! Your account is ready: review apps, share sponsored posts and invite friends with your code {{referral_code}} to start earning.'],
            ['referral_signup', 'Referral signup', '{{referred_username}} joined with your referral code', $this->referralBody(), '{{referred_username}} just joined {{site_name}} with your referral code {{referral_code}}. Open the app to see your referrals.'],
            ['review_decision', 'App review decision', 'Review update · {{app_name}}', 'Hello {{fullname}},\n\n{{message}}\n\nThanks,\n{{site_name}}', 'App review update: {{app_name}} — {{status}}. {{message}}'],
            ['ad_share_decision', 'Ad share decision', 'Ad share update · {{ad_title}}', 'Hello {{fullname}},\n\n{{message}}\n\nThanks,\n{{site_name}}', 'Ad share update: {{ad_title}} — {{status}}. {{message}}'],
            ['manual_deposit_decision', 'Manual top-up decision', 'Top-up update · {{status}}', 'Hello {{fullname}},\n\n{{message}}\n\nThanks,\n{{site_name}}', 'Top-up update: {{message}}'],
            ['withdrawal_decision', 'Withdrawal decision', 'Withdrawal update · {{status}}', 'Hello {{fullname}},\n\n{{message}}\n\nThanks,\n{{site_name}}', 'Withdrawal update: {{message}}'],
            ['review_submitted', 'App review submitted', 'Review received · {{app_name}}', 'Hello {{fullname}},\n\nWe received your review for {{app_name}}. It is awaiting review by our moderation team.\n\n{{site_name}}', 'We received your review for {{app_name}}. It is awaiting moderation.'],
            ['ad_share_submitted', 'Ad share proof submitted', 'Share proof received · {{ad_title}}', 'Hello {{fullname}},\n\nWe received your share proof for {{ad_title}}. It is awaiting verification.\n\n{{site_name}}', 'We received your share proof for {{ad_title}}. It is awaiting verification.'],
            ['subscription_activated', 'Subscription activated', 'You joined {{plan_name}}', 'Hello {{fullname}},\n\nYour {{plan_name}} package is active until {{ends_at}}.\n\n{{site_name}}', 'Your {{plan_name}} package is active until {{ends_at}}.'],
            ['withdrawal_requested', 'Withdrawal requested', 'Withdrawal request received · {{amount}} {{currency}}', 'Hello {{fullname}},\n\nYour withdrawal request for {{amount}} {{currency}} was received and is pending processing.\nReference: {{reference}}\n\n{{site_name}}', 'Your withdrawal request for {{amount}} {{currency}} was received. Reference: {{reference}}.'],
            ['manual_deposit_submitted', 'Manual top-up submitted', 'Top-up proof received · {{amount}} {{currency}}', 'Hello {{fullname}},\n\nYour manual top-up proof for {{amount}} {{currency}} was received and is awaiting approval.\nReference: {{reference}}\n\n{{site_name}}', 'Your manual top-up proof for {{amount}} {{currency}} was received and is awaiting approval.'],
            ['topup_completed', 'Top-up completed', 'Top-up received · {{amount}} {{currency}}', 'Hello {{fullname}},\n\nYour top-up of {{amount}} {{currency}} has been added to your Top-up Funds wallet.\nReference: {{reference}}\n\n{{site_name}}', 'Your top-up of {{amount}} {{currency}} has been credited.'],
            ['support_ticket_reply', 'Support ticket reply', 'Support replied · {{ticket_number}}', 'Hello {{fullname}},\n\nOur support team replied to ticket {{ticket_number}}: {{ticket_subject}}\n\n{{reply}}\n\nOpen the app to continue the conversation.\n{{site_name}}', 'Support replied to ticket {{ticket_number}}: {{reply}}'],
            ['campaign_decision', 'Campaign decision', 'Campaign update · {{title}}', 'Hello {{fullname}},\n\n{{message}}\n\nThanks,\n{{site_name}}', '{{message}}'],
            ['payment_verified', 'Gateway payment verified', 'Payment verified · {{currency}}', 'Hello {{fullname}},\n\n{{message}}\n\nThanks,\n{{site_name}}', '{{message}}'],
            ['payment_rejected', 'Gateway payment not verified', 'Payment not verified · {{currency}}', 'Hello {{fullname}},\n\n{{message}}\n\nThanks,\n{{site_name}}', '{{message}}'],
            ['admin_message', 'Message from the team', '{{title}}', 'Hello {{fullname}},\n\n{{message}}\n\n{{site_name}}', '{{message}}'],
            ['package_addon_trial_credit', 'Free proxy trial unlocked', 'Free trial unlocked', 'Hello {{fullname}},\n\n{{message}}\n\n{{site_name}}', '{{message}}'],
            ['package_addon_trial_started', 'Free proxy trial started', 'Your free proxy trial has started', 'Hello {{fullname}},\n\n{{message}}\n\n{{site_name}}', '{{message}}'],
            ['package_addon_trial_ending', 'Free proxy trial ending', 'Your free proxy trial ends soon', 'Hello {{fullname}},\n\n{{message}}\n\n{{site_name}}', '{{message}}'],
            ['package_addon_trial_ended', 'Free proxy trial ended', 'Your free proxy trial has ended', 'Hello {{fullname}},\n\n{{message}}\n\n{{site_name}}', '{{message}}'],
            ['password_reset', 'Password reset code', 'Reset your {{site_name}} password', 'Hello {{fullname}},\n\nUse this one-time code to reset your password:\n\n{{code}}\n\nThis code expires in 60 minutes. If you did not request it, ignore this email.\n\n{{site_name}}', ''],
        ];

        return array_map(static function (array $item): array {
            [$act, $name, $subject, $email, $push] = $item;
            $codes = [];
            preg_match_all('/\{\{\s*([a-zA-Z0-9_.-]+)\s*\}\}/', $subject."\n".$email."\n".$push, $matches);
            foreach (array_unique($matches[1] ?? []) as $code) $codes[$code] = ucfirst(str_replace(['_', '.'], ' ', $code));

            return [
                'act' => $act,
                'name' => $name,
                'subject' => $subject,
                'email_body' => $email,
                'sms_body' => null,
                'shortcodes' => json_encode($codes, JSON_THROW_ON_ERROR),
                'email_status' => true,
                'sms_status' => false,
                'firebase_status' => $act !== 'password_reset',
                'firebase_body' => $push,
            ];
        }, $rows);
    }

    /**
     * Welcome email body. The shared layout supplies the header, platform prompt
     * and footer, so this is the card the member reads first: three ways to earn,
     * one button, and their own referral code.
     *
     * Table-based with inline styles only — the sanitizer keeps exactly these
     * tags and declarations, and email clients drop anything cleverer.
     */
    private function welcomeBody(): string
    {
        return <<<'HTML'
<h2 style="margin:0 0 12px;color:#0b3d2c;font-size:22px;line-height:1.3">Welcome to {{site_name}}, {{fullname}} 👋</h2>
<p style="margin:0 0 18px;color:#132d23;font-size:15px;line-height:1.65">Your account is ready. {{site_name}} pays members to review apps, share sponsored posts and bring friends along — here is where to start.</p>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 20px;border:1px solid #dce6df;border-radius:12px">
<tbody>
<tr>
<td width="34%" valign="top" style="padding:18px 14px 18px 18px">
<div style="margin:0 0 6px;color:#08734f;font-size:15px;font-weight:700">1. Review apps</div>
<p style="margin:0;color:#4b5f55;font-size:13px;line-height:1.6">Pick a task from the store, review the app, and the reward lands in your wallet once our team approves it.</p>
</td>
<td width="33%" valign="top" style="padding:18px 14px">
<div style="margin:0 0 6px;color:#08734f;font-size:15px;font-weight:700">2. Share sponsored posts</div>
<p style="margin:0;color:#4b5f55;font-size:13px;line-height:1.6">Post the ad on your channel, upload your proof, and get paid per verified share.</p>
</td>
<td width="33%" valign="top" style="padding:18px 18px 18px 14px">
<div style="margin:0 0 6px;color:#08734f;font-size:15px;font-weight:700">3. Invite friends</div>
<p style="margin:0;color:#4b5f55;font-size:13px;line-height:1.6">Share your referral code and earn when the people you invite subscribe or complete their first task.</p>
</td>
</tr>
</tbody>
</table>
<table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 0 20px">
<tr><td style="background-color:#21a976;border-radius:8px;padding:14px 26px"><a href="{{site_url}}" style="color:#ffffff;font-size:15px;font-weight:700;text-decoration:none">Open {{site_name}}</a></td></tr>
</table>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 16px;background-color:#f4faf6;border-radius:10px">
<tr><td style="padding:16px 18px">
<div style="margin:0 0 4px;color:#0b3d2c;font-size:13px;font-weight:700">Your referral code</div>
<div style="margin:0 0 6px;color:#08734f;font-size:20px;font-weight:700">{{referral_code}}</div>
<p style="margin:0;color:#4b5f55;font-size:13px;line-height:1.6">Every friend who joins with this code is tracked to your account. Watch your referrals from the Referrals page in the app.</p>
</td></tr>
</table>
<p style="margin:0;color:#4b5f55;font-size:13px;line-height:1.6">Questions? Reply to this email or reach our support team from the app — we are happy to help you earn your first reward.</p>
HTML;
    }

    /**
     * Referral signup body, sent to the member whose code was used. It carries
     * only the new member's public identity (name, username, join date) and the
     * code itself, so the referrer can place the signup without an extra lookup.
     */
    private function referralBody(): string
    {
        return <<<'HTML'
<h2 style="margin:0 0 12px;color:#0b3d2c;font-size:22px;line-height:1.3">Good news, {{fullname}} 🎉</h2>
<p style="margin:0 0 18px;color:#132d23;font-size:15px;line-height:1.65">Someone just created a {{site_name}} account with your referral code. They are on their way — and you are credited for the signup.</p>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 20px;background-color:#f4faf6;border:1px solid #dce6df;border-radius:12px">
<tbody>
<tr>
<td valign="top" style="padding:18px 16px 18px 18px">
<div style="margin:0 0 4px;color:#7b8c83;font-size:12px;font-weight:700">NEW SIGNUP</div>
<div style="margin:0 0 4px;color:#132d23;font-size:17px;font-weight:700">{{referred_name}}</div>
<div style="margin:0;color:#4b5f55;font-size:13px">@{{referred_username}} &middot; joined {{joined_at}}</div>
</td>
<td valign="top" align="right" style="padding:18px 18px 18px 16px;text-align:right">
<div style="margin:0 0 4px;color:#7b8c83;font-size:12px;font-weight:700">YOUR CODE</div>
<div style="margin:0;color:#08734f;font-size:17px;font-weight:700">{{referral_code}}</div>
</td>
</tr>
</tbody>
</table>
<div style="margin:0 0 10px;color:#0b3d2c;font-size:15px;font-weight:700">What happens next</div>
<ul style="margin:0 0 20px;padding-left:18px;color:#4b5f55;font-size:14px;line-height:1.7">
<li style="margin:0 0 6px">You earn a referral bonus when they subscribe to a package or complete their first task, depending on the plan you are on.</li>
<li style="margin:0 0 6px">Rewards are credited to your Referral wallet and appear in your transaction history.</li>
<li style="margin:0">Keep sharing your code — every signup that uses it counts.</li>
</ul>
<table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 0 18px">
<tr><td style="background-color:#21a976;border-radius:8px;padding:14px 26px"><a href="{{site_url}}" style="color:#ffffff;font-size:15px;font-weight:700;text-decoration:none">See your referrals</a></td></tr>
</table>
<p style="margin:0;color:#4b5f55;font-size:13px;line-height:1.6">You receive this email because referral updates are switched on for your account. You can change that any time in the app's notification settings.</p>
HTML;
    }
}
