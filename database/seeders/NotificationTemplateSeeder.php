<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * The shipped wording of every notification template.
 *
 * `email_body` is designed HTML — a heading, a status pill, a detail card, a
 * "what happens next" list and a promotional block with a call to action — and
 * `firebase_body` is the plain-text version of the same message (it is what a
 * push notification shows). Both are wrapped in the shared layout from
 * `EmailLayout`, so the header, platform prompt and footer are added once for
 * every email.
 *
 * The markup uses only the tags and declarations the template sanitiser keeps
 * (tables, `p`, `div`, `ul`, `li`, `a`; inline `color`, `background-color`,
 * `padding`, `border`, `border-radius`, `font-size`, `font-weight`,
 * `line-height`, `margin`, `text-align`), and every link is written as
 * `href="{{site_url}}"` so a seeded call to action survives editing in the
 * console and resolves to a real, scheme-checked URL when the mail is sent.
 *
 * Tokens come from the notification itself: `{{fullname}}`, `{{site_name}}`,
 * `{{site_url}}`, `{{title}}` and `{{message}}` are always present, the rest are
 * the `data` keys each action attaches (see docs/notification-templates.md).
 */
class NotificationTemplateSeeder extends Seeder
{
    public function run(): void
    {
        $now = now();
        $rows = array_map(
            static fn (array $row): array => [...$row, 'created_at' => $now, 'updated_at' => $now],
            $this->rows(),
        );

        DB::table('notification_templates')->insertOrIgnore($rows);
    }

    /**
     * The shipped defaults keyed by `act`, without the stale check.
     *
     * A migration uses this to refresh a deployment whose rows still hold the
     * original plain-text bodies, and the console uses the same data when it
     * previews a template.
     *
     * @return array<string, array<string, mixed>>
     */
    public function shipped(): array
    {
        $shipped = [];
        foreach ($this->rows() as $row) {
            $shipped[$row['act']] = $row;
        }

        return $shipped;
    }

    /** @return list<array<string, mixed>> */
    private function rows(): array
    {
        $rows = [
            // Onboarding: the first two emails a new member sees.
            ['welcome', 'Welcome message', 'Welcome to {{site_name}}, {{fullname}}', $this->welcomeBody(), 'Welcome to {{site_name}}, {{fullname}}! Your account is ready: review apps, share sponsored posts and invite friends with your code {{referral_code}} to start earning.'],
            ['referral_signup', 'Referral signup', '{{referred_username}} joined with your referral code', $this->referralBody(), '{{referred_username}} just joined {{site_name}} with your referral code {{referral_code}}. Open the app to see your referrals.'],

            // Moderation decisions.
            ['review_decision', 'App review decision', 'Review {{status}} · {{app_name}}', $this->body([
                'heading' => 'Review update: {{app_name}}',
                'intro' => 'Our moderation team finished checking the review you submitted for <strong>{{app_name}}</strong>. Here is where it stands.',
                'status' => ['{{status}}', 'neutral'],
                'rows' => [
                    ['App', '{{app_name}}'],
                    ['Decision', '{{status}}'],
                    ['Decided', '{{decided_at}}'],
                ],
                'note' => '{{message}}',
                'note_tone' => 'neutral',
                'steps' => [
                    'Approved reviews credit the reward to your <strong>Review wallet</strong> immediately — no claim needed.',
                    'If it was rejected, the reason is in the note above — fix that and pick up your next task from the list.',
                    'Open the wallet tab any time to see the reward land and its transaction record.',
                ],
                'promo' => ['More apps are waiting', 'New review tasks are added every day, and each approved review is paid straight into your wallet. Pick the next one while you are here.', 'Find a new task'],
            ]), 'Review update: {{app_name}} — {{status}}. {{message}} Open {{site_name}} to see the reward in your wallet and pick your next task.'],

            ['ad_share_decision', 'Ad share decision', 'Ad share {{status}} · {{ad_title}}', $this->body([
                'heading' => 'Share proof update: {{ad_title}}',
                'intro' => 'We checked the proof you submitted for <strong>{{ad_title}}</strong>. This is the outcome.',
                'status' => ['{{status}}', 'neutral'],
                'rows' => [
                    ['Campaign', '{{ad_title}}'],
                    ['Decision', '{{status}}'],
                    ['Decided', '{{decided_at}}'],
                ],
                'note' => '{{message}}',
                'note_tone' => 'neutral',
                'steps' => [
                    'Validated shares are paid into your <strong>Share wallet</strong> at the rate shown on the campaign.',
                    'A rejected share keeps its reason on record, so you can see exactly what to fix before your next post.',
                    'Post the exact caption and link the campaign asks for — that is what our team checks.',
                ],
                'promo' => ['Turn your audience into income', 'Fresh sponsored campaigns go live every week across different niches. Check what is available for your channel.', 'Browse sponsored ads'],
            ]), 'Ad share update: {{ad_title}} — {{status}}. {{message}} Open {{site_name}} to see the payout and browse more campaigns.'],

            ['review_submitted', 'App review submitted', 'Review received · {{app_name}}', $this->body([
                'heading' => 'We received your review',
                'intro' => 'Thanks for reviewing <strong>{{app_name}}</strong>. Your submission is in the queue and our moderation team is checking it now.',
                'status' => ['Pending review', 'gold'],
                'rows' => [
                    ['App', '{{app_name}}'],
                    ['Status', 'Pending review'],
                ],
                'steps' => [
                    'Our team checks the review against the task requirements and records the decision.',
                    'You will get another email and a push the moment a decision is made.',
                    'Approved rewards are credited to your <strong>Review wallet</strong> automatically.',
                ],
                'promo' => ['Keep the momentum going', 'While this one is in the queue, you can pick up another review task. Every approved review earns.', 'Start another review'],
            ]), 'We received your review for {{app_name}}. It is awaiting moderation and we will email you the decision as soon as it is made.'],

            ['ad_share_submitted', 'Ad share proof submitted', 'Share proof received · {{ad_title}}', $this->body([
                'heading' => 'Share proof received',
                'intro' => 'Your proof for <strong>{{ad_title}}</strong> is in. Our team will verify it against the campaign requirements.',
                'status' => ['Pending verification', 'gold'],
                'rows' => [
                    ['Campaign', '{{ad_title}}'],
                    ['Channel', '{{channel}}'],
                    ['Status', 'Pending verification'],
                ],
                'steps' => [
                    'We check that the post is live, public and matches the required caption and link.',
                    'You will be emailed as soon as the share is validated or sent back with a reason.',
                    'Validated rewards land in your <strong>Share wallet</strong>.',
                ],
                'promo' => ['More campaigns, more earnings', 'New sponsored posts are added weekly. Queue another share while this one is being verified.', 'Browse sponsored ads'],
            ]), 'We received your share proof for {{ad_title}}. Our team is verifying it and will email you once it is validated or sent back.'],

            ['subscription_activated', 'Subscription activated', 'You joined {{plan_name}}', $this->body([
                'heading' => 'Your {{plan_name}} package is live 🎉',
                'intro' => 'You are in. <strong>{{plan_name}}</strong> is active on your account and the tasks, limits and rates for that package are unlocked.',
                'status' => ['Active', 'green'],
                'rows' => [
                    ['Package', '{{plan_name}}'],
                    ['Active until', '{{ends_at}}'],
                ],
                'steps' => [
                    'Open the task list — the reviews and shares available to your package are now visible.',
                    'Withdrawal limits, fees and processing times follow the package terms shown at checkout.',
                    'Renew before the end date to keep the same rates without a break.',
                ],
                'promo' => ['Make the package pay for itself', 'Members on paid packages earn the most from daily reviews and sponsored shares. Start with one task today.', 'Open my task list'],
            ]), 'Your {{plan_name}} package is active until {{ends_at}}. Your task list is unlocked — open {{site_name}} and start earning.'],

            // Withdrawals.
            ['withdrawal_requested', 'Withdrawal requested', 'Withdrawal request received · {{amount}} {{currency}}', $this->body([
                'heading' => 'Withdrawal request received',
                'intro' => 'We have your withdrawal request and the funds are reserved from your wallet while it is processed.',
                'highlight' => ['Amount requested', '{{currency}} {{amount}}'],
                'rows' => [
                    ['Reference', '{{reference}}'],
                    ['Wallet', '{{wallet}}'],
                    ['Status', 'Pending processing'],
                ],
                'steps' => [
                    'Our team reviews withdrawal requests during business hours and processes them in the order they arrive.',
                    'You will get an email and a push as soon as your request is paid or returned with a reason.',
                    'Keep your payout account details up to date — a wrong account number delays payment.',
                ],
                'promo' => ['Keep your balance growing', 'Approved task rewards stay in your wallet, ready for the next payout. There are tasks waiting for you now.', 'Find a task'],
            ]), 'Your withdrawal request for {{amount}} {{currency}} was received. Reference: {{reference}}. We will email you as soon as it is paid.'],

            ['withdrawal_decision', 'Withdrawal decision', 'Withdrawal {{status}} · {{amount}} {{currency}}', $this->body([
                'heading' => 'Withdrawal {{status}}',
                'intro' => 'We have finished processing the withdrawal request below.',
                'highlight' => ['Amount', '{{currency}} {{amount}}'],
                'rows' => [
                    ['Reference', '{{reference}}'],
                    ['Wallet', '{{wallet}}'],
                    ['Status', '{{status}}'],
                    ['Processed', '{{processed_at}}'],
                ],
                'note' => '{{message}}',
                'note_tone' => 'neutral',
                'steps' => [
                    'A paid withdrawal has left your wallet; your bank or payout provider completes the final transfer to your account.',
                    'If the payment was returned, the reserved funds are back in your wallet and visible immediately.',
                    'Quote the reference above when you contact support about this payout.',
                ],
                'promo' => ['Ready for the next payout?', 'Your balance is what you make of it — every approved review and share adds to it. Keep earning.', 'View my wallet'],
            ]), 'Withdrawal update: {{message}} Open {{site_name}} to see the reference and status in your wallet history.'],

            // Manual (bank transfer) top-ups.
            ['manual_deposit_submitted', 'Manual top-up submitted', 'Top-up proof received · {{amount}} {{currency}}', $this->body([
                'heading' => 'Top-up proof received',
                'intro' => 'Thanks — we have your bank transfer proof and the amount below is queued for approval.',
                'highlight' => ['Amount submitted', '{{currency}} {{amount}}'],
                'rows' => [
                    ['Reference', '{{reference}}'],
                    ['Status', 'Awaiting approval'],
                ],
                'steps' => [
                    'A finance administrator matches the transfer against the bank statement before anything is credited.',
                    'Approved top-ups are credited to your <strong>Top-up Funds</strong> wallet and can be moved to an earning wallet.',
                    'If the details do not match you will get an email explaining what to resend.',
                ],
                'promo' => ['Put the funds to work', 'Once approved, transfer your top-up balance into a review or share wallet and start earning on tasks.', 'Open my wallet'],
            ]), 'Your manual top-up proof for {{amount}} {{currency}} was received and is awaiting approval. We will email you once it is reviewed.'],

            ['manual_deposit_decision', 'Manual top-up decision', 'Top-up {{status}} · {{amount}} {{currency}}', $this->body([
                'heading' => 'Top-up {{status}}',
                'intro' => 'Our finance team has reviewed the bank transfer you submitted.',
                'highlight' => ['Amount', '{{currency}} {{amount}}'],
                'rows' => [
                    ['Reference', '{{reference}}'],
                    ['Status', '{{status}}'],
                ],
                'note' => '{{message}}',
                'note_tone' => 'neutral',
                'steps' => [
                    'Approved top-ups are credited to <strong>Top-up Funds</strong> immediately and appear in your wallet history.',
                    'From there you can move the balance into a review, share or referral wallet whenever you are ready.',
                    'A rejected transfer is never lost — contact support with the same reference to have it rechecked.',
                ],
                'promo' => ['Start earning today', 'Top-up funds unlock the paid task groups. Transfer what you need and pick your first task.', 'Open my wallet'],
            ]), 'Top-up update: {{message}} Approved top-ups are available in your Top-up Funds wallet right away.'],

            ['topup_completed', 'Top-up completed', 'Top-up received · {{amount}} {{currency}}', $this->body([
                'heading' => 'Top-up received ✅',
                'intro' => 'Your payment was confirmed and the money is already in your <strong>Top-up Funds</strong> wallet.',
                'highlight' => ['Amount credited', '{{currency}} {{amount}}'],
                'rows' => [
                    ['Reference', '{{reference}}'],
                    ['Wallet', 'Top-up Funds'],
                    ['Status', 'Paid'],
                ],
                'steps' => [
                    'Top-up funds can be moved to a review, share, referral or bonus wallet from the wallet screen.',
                    'Every movement is recorded in your transaction history with its own reference.',
                    'Keep this email for your records — it is your receipt for the payment.',
                ],
                'promo' => ['Your next reward is one task away', 'Transfer the balance and pick a review or share to start earning from it.', 'Open my wallet'],
            ]), 'Your top-up of {{amount}} {{currency}} has been credited to your Top-up Funds wallet. Move it to a review or share wallet to start earning.'],

            // Support.
            ['support_ticket_reply', 'Support ticket reply', 'Support replied · {{ticket_number}}', $this->body([
                'heading' => 'New reply on {{ticket_number}}',
                'intro' => 'Our support team answered your ticket <strong>{{ticket_subject}}</strong>. The reply is below.',
                'rows' => [
                    ['Ticket', '{{ticket_number}}'],
                    ['Subject', '{{ticket_subject}}'],
                ],
                'note' => '{{reply}}',
                'note_tone' => 'green',
                'steps' => [
                    'Reply from the ticket screen in the app so the whole conversation stays in one place.',
                    'Add screenshots or the reference number when it helps us trace a payment.',
                    'You can add screenshots or the payment reference from the same screen whenever you need to.',
                ],
                'promo' => ['We are here whenever you need us', 'Account questions, payments or withdrawals — the support desk is one tap away in the app.', 'Open support'],
            ]), 'Support replied to ticket {{ticket_number}}: {{reply}} Open {{site_name}} to reply and keep the conversation in one place.'],

            // Campaign orders.
            ['campaign_decision', 'Campaign decision', 'Campaign update · {{title}}', $this->body([
                'heading' => '{{title}}',
                'intro' => 'Here is the decision on the campaign you submitted.',
                'rows' => [
                    ['Campaign', '{{campaign_name}}'],
                    ['Platform', '{{platform}}'],
                    ['Status', '{{status}}'],
                ],
                'note' => '{{message}}',
                'note_tone' => 'neutral',
                'steps' => [
                    'Approved campaigns go live on the platform you chose and stay up for the duration you paid for.',
                    'A rejected campaign returns its budget to your top-up wallet; only the service fee is retained.',
                    'You can edit the creative and submit a new campaign at any time.',
                ],
                'promo' => ['Get your app in front of the right audience', 'Sponsored campaigns put your app on the feeds of members who review and recommend apps every day.', 'Create a campaign'],
            ]), 'Campaign update: {{message}} Open {{site_name}} to see the campaign status and your wallet credits.'],

            // Gateway payments settled by an administrator.
            ['payment_verified', 'Gateway payment verified', 'Payment verified · {{currency}} {{amount}}', $this->body([
                'heading' => 'Payment verified ✅',
                'intro' => 'We confirmed the payment below and your account has been updated.',
                'highlight' => ['Amount', '{{currency}} {{amount}}'],
                'rows' => [
                    ['Reference', '{{reference}}'],
                    ['Provider', '{{provider}}'],
                    ['Status', 'Verified'],
                ],
                'note' => '{{message}}',
                'note_tone' => 'green',
                'steps' => [
                    'Whatever the payment was for, the result is already on your account — check the wallet or package screen.',
                    'Your wallet history keeps the reference, the amount and the date of the update.',
                    'Need a receipt? This email is it — keep the reference above for your records.',
                ],
                'promo' => ['Make your next payment count', 'Top up once and choose the task group that matches your budget and your time.', 'Open my wallet'],
            ]), '{{message}} Your wallet history has the full record — open {{site_name}} to keep earning.'],

            ['payment_rejected', 'Gateway payment not verified', 'Payment not verified · {{currency}} {{amount}}', $this->body([
                'heading' => 'We could not verify this payment',
                'intro' => 'The payment below could not be matched to a confirmed provider transaction, so nothing was credited yet.',
                'highlight' => ['Amount', '{{currency}} {{amount}}'],
                'rows' => [
                    ['Reference', '{{reference}}'],
                    ['Provider', '{{provider}}'],
                    ['Status', 'Not verified'],
                ],
                'note' => '{{message}}',
                'note_tone' => 'red',
                'steps' => [
                    'Send your payment receipt or bank alert to support with the reference above.',
                    'If your bank shows a debit, do not pay again — support can trace and credit the original payment.',
                    'Most mismatches are a wrong reference or a payment made to an old account number.',
                ],
                'promo' => ['Talk to us before paying again', 'Our support team can trace a provider payment with the reference and your receipt.', 'Open support'],
            ]), '{{message}} Send your receipt to support and we will trace it; please do not pay a second time.'],

            // Free text from the team.
            ['admin_message', 'Message from the team', '{{title}}', $this->body([
                'heading' => '{{title}}',
                'intro' => 'A message from the {{site_name}} team.',
                'note' => '{{message}}',
                'note_tone' => 'green',
                'steps' => [
                    'You can read this message again in the notification inbox in the app.',
                    'Reply to this email if it raises a question — it reaches the same team.',
                ],
                'promo' => ['What is new on {{site_name}}', 'New apps, fresh campaigns and better payout options are added regularly. Take a look at what you can earn today.', 'Open {{site_name}}'],
            ]), '{{message}} — a message from the {{site_name}} team. You can read it again in the app inbox.'],

            // Free proxy trials.
            ['package_addon_trial_credit', 'Free proxy trial unlocked', 'Free trial unlocked · {{package_addon_name}}', $this->body([
                'heading' => 'Your free {{package_addon_name}} trial is ready 🎁',
                'intro' => 'It came with your package at no cost: a one-time trial of the {{package_addon_name}} add-on, worth <strong>{{credit_label}}</strong>.',
                'status' => ['Ready to start', 'green'],
                'rows' => [
                    ['Add-on', '{{package_addon_name}}'],
                    ['Trial length', '{{trial_days}} days'],
                    ['Value', '{{credit_label}}'],
                ],
                'steps' => [
                    'Start the trial from the add-ons page — it only begins counting when you activate it.',
                    'While it runs you can submit app reviews without buying the proxy first.',
                    'When it ends, buy or renew the add-on to keep reviewing without a break.',
                ],
                'promo' => ['Reviews without the setup cost', 'The proxy add-on keeps your review submissions compliant. Try it free, then decide.', 'See my add-ons'],
            ]), 'Your package came with a free {{trial_days}}-day {{package_addon_name}} trial worth {{credit_label}}. Start it from the add-ons page.'],

            ['package_addon_trial_started', 'Free proxy trial started', 'Your free {{package_addon_name}} trial has started', $this->body([
                'heading' => 'Your free {{package_addon_name}} trial has started',
                'intro' => 'The trial is live and running until <strong>{{ends_on}}</strong> — that is {{trial_days}} days of reviews without buying the add-on.',
                'status' => ['Active', 'green'],
                'rows' => [
                    ['Add-on', '{{package_addon_name}}'],
                    ['Started', 'Today'],
                    ['Ends', '{{ends_on}}'],
                ],
                'steps' => [
                    'Review tasks are available to you for the whole trial — no extra purchase needed.',
                    'We will email you a few days before it ends so you can renew in time.',
                    'Buying the add-on before the trial ends keeps your history and your reviews moving.',
                ],
                'promo' => ['Do not lose your streak', 'Renew the add-on before {{ends_on}} and keep submitting reviews without a pause.', 'Renew the add-on'],
            ]), 'Your {{trial_days}}-day {{package_addon_name}} trial runs until {{ends_on}}. Reviews are unlocked for the whole trial.'],

            ['package_addon_trial_ending', 'Free proxy trial ending', 'Your free {{package_addon_name}} trial ends soon', $this->body([
                'heading' => 'Your free trial is almost over',
                'intro' => 'Your {{package_addon_name}} trial ends on <strong>{{ends_on}}</strong>. After that, review submissions need an active add-on.',
                'status' => ['Ending soon', 'gold'],
                'rows' => [
                    ['Add-on', '{{package_addon_name}}'],
                    ['Ends', '{{ends_on}}'],
                ],
                'steps' => [
                    'Renew before the end date and nothing changes — your reviews keep flowing.',
                    'If you let it lapse, buying later also works, but reviews wait in the meantime.',
                    'Your past submissions and rewards are never affected by the trial ending.',
                ],
                'promo' => ['Renew now, keep reviewing', 'Buy or renew the {{package_addon_name}} add-on in two taps and carry on with your task list.', 'Renew the add-on'],
            ]), 'Your free {{package_addon_name}} trial ends on {{ends_on}}. Renew to keep submitting reviews.'],

            ['package_addon_trial_ended', 'Free proxy trial ended', 'Your free {{package_addon_name}} trial has ended', $this->body([
                'heading' => 'Your free trial has ended',
                'intro' => 'The {{package_addon_name}} trial finished on <strong>{{ends_on}}</strong>. Review submissions now need an active add-on.',
                'status' => ['Ended', 'red'],
                'rows' => [
                    ['Add-on', '{{package_addon_name}}'],
                    ['Ended', '{{ends_on}}'],
                ],
                'steps' => [
                    'Buy or renew the add-on to unlock review submissions again immediately.',
                    'Rewards already credited and pending reviews are unaffected.',
                    'Your package stays active — only the proxy add-on needs renewing.',
                ],
                'promo' => ['Pick up where you left off', 'Renew the {{package_addon_name}} add-on and your task list is available again straight away.', 'Renew the add-on'],
            ]), 'Your free {{package_addon_name}} trial ended on {{ends_on}}. Buy or renew the add-on to keep reviewing.'],

            ['password_reset', 'Password reset code', 'Reset your {{site_name}} password', $this->body([
                'heading' => 'Reset your password',
                'intro' => 'Hello {{fullname}}. Use the one-time code below to set a new password for your {{site_name}} account.',
                'code' => ['label' => 'Your reset code', 'value' => '{{code}}', 'caption' => 'Expires in {{expires_in_minutes}} minutes'],
                'steps' => [
                    'Enter the code on the reset screen in the app, then choose your new password.',
                    'The code works once — request a new reset if it expires before you use it.',
                    'If you did not ask for a reset, ignore this email — your password has not changed.',
                ],
                'closing' => 'For your security we never ask for this code by phone, chat or social media.',
            ]), ''],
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
     * Compose one designed email body.
     *
     * Every part is optional except `heading`; the order is always heading,
     * intro, amount highlight, status pill, detail card, note, next steps,
     * promotional block and closing line.
     *
     * @param  array{
     *     heading: string,
     *     intro?: string,
     *     highlight?: array{0: string, 1: string},
     *     status?: array{0: string, 1: string},
     *     rows?: list<array{0: string, 1: string}>,
     *     note?: string,
     *     note_tone?: string,
     *     steps?: list<string>,
     *     promo?: array{0: string, 1: string, 2: string},
     *     code?: array{label: string, value: string, caption?: string},
     *     closing?: string
     * }  $parts
     */
    private function body(array $parts): string
    {
        $html = '<h2 style="margin:0 0 10px;color:#0b3d2c;font-size:22px;line-height:1.3">'.$parts['heading'].'</h2>';

        if (! empty($parts['intro'])) {
            $html .= '<p style="margin:0 0 16px;color:#132d23;font-size:15px;line-height:1.65">'.$parts['intro'].'</p>';
        }

        if (! empty($parts['highlight'])) {
            $html .= $this->highlight($parts['highlight'][0], $parts['highlight'][1]);
        }

        if (isset($parts['code'])) {
            $html .= $this->codeBox($parts['code']['label'], $parts['code']['value'], $parts['code']['caption'] ?? null);
        }

        if (! empty($parts['status'])) {
            $html .= $this->pill($parts['status'][0], $parts['status'][1]);
        }

        if (! empty($parts['rows'])) {
            $html .= $this->details($parts['rows']);
        }

        if (! empty($parts['note'])) {
            $html .= $this->note($parts['note'], $parts['note_tone'] ?? 'gold');
        }

        if (! empty($parts['steps'])) {
            $html .= $this->steps($parts['steps']);
        }

        if (! empty($parts['promo'])) {
            $html .= $this->promo($parts['promo'][0], $parts['promo'][1], $parts['promo'][2]);
        }

        if (! empty($parts['closing'])) {
            $html .= '<p style="margin:0;color:#7b8c83;font-size:12px;line-height:1.6">'.$parts['closing'].'</p>';
        }

        return $html;
    }

    /** A tinted card with a label and an amount — the figure the member cares about. */
    private function highlight(string $label, string $value): string
    {
        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 18px;background-color:#f4faf6;border-radius:12px">'
            .'<tr><td style="padding:16px 20px">'
            .'<div style="margin:0 0 4px;color:#7b8c83;font-size:12px;font-weight:700">'.$label.'</div>'
            .'<div style="margin:0;color:#0b3d2c;font-size:24px;font-weight:700;line-height:1.2">'.$value.'</div>'
            .'</td></tr></table>';
    }

    /** The one-time code block used by password reset. */
    private function codeBox(string $label, string $value, ?string $caption = null): string
    {
        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 18px;background-color:#f4faf6;border:1px solid #dce6df;border-radius:12px">'
            .'<tr><td align="center" style="padding:22px 18px">'
            .'<div style="margin:0 0 8px;color:#7b8c83;font-size:12px;font-weight:700">'.$label.'</div>'
            .'<div style="margin:0;color:#0b3d2c;font-size:32px;font-weight:700;line-height:1.2">'.$value.'</div>'
            .($caption !== null ? '<div style="margin:10px 0 0;color:#7b8c83;font-size:12px">'.$caption.'</div>' : '')
            .'</td></tr></table>';
    }

    /** Small rounded status chip: green (good), gold (waiting), red (needs action), neutral. */
    private function pill(string $label, string $tone): string
    {
        [$background, $colour] = match ($tone) {
            'green' => ['#e7f5ee', '#08734f'],
            'red' => ['#fdeceb', '#b42318'],
            'neutral' => ['#eef3ef', '#3f5648'],
            default => ['#fdf4e3', '#8a5a00'],
        };

        return '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 0 16px"><tr>'
            .'<td style="background-color:'.$background.';border-radius:999px;padding:5px 12px;color:'.$colour.';font-size:12px;font-weight:700">'.$label.'</td>'
            .'</tr></table>';
    }

    /**
     * The facts of the event, as a two-column card.
     *
     * @param  list<array{0: string, 1: string}>  $rows
     */
    private function details(array $rows): string
    {
        $html = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 18px;border:1px solid #dce6df;border-radius:12px"><tbody>';
        $last = count($rows) - 1;

        foreach (array_values($rows) as $index => [$label, $value]) {
            $divider = $index < $last ? 'border-bottom:1px solid #eef3ef;' : '';
            $html .= '<tr>'
                .'<td style="padding:11px 18px;'.$divider.'color:#7b8c83;font-size:13px;line-height:1.5">'.$label.'</td>'
                .'<td align="right" style="padding:11px 18px;'.$divider.'color:#132d23;font-size:14px;font-weight:700;line-height:1.5">'.$value.'</td>'
                .'</tr>';
        }

        return $html.'</tbody></table>';
    }

    /** A highlighted explanation — the decision reason, an admin note or a support reply. */
    private function note(string $html, string $tone): string
    {
        [$background, $colour] = match ($tone) {
            'green' => ['#f2fbf6', '#08734f'],
            'red' => ['#fdf3f2', '#b42318'],
            default => ['#fdf8ec', '#8a5a00'],
        };

        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 18px;background-color:'.$background.';border-radius:10px">'
            .'<tr><td style="padding:16px 18px">'
            .'<p style="margin:0;color:#3b4b43;font-size:14px;line-height:1.65">'.$html.'</p>'
            .'</td></tr></table>';
    }

    /**
     * @param  list<string>  $items
     */
    private function steps(array $items): string
    {
        $html = '<div style="margin:0 0 8px;color:#0b3d2c;font-size:14px;font-weight:700">What happens next</div>'
            .'<ul style="margin:0 0 20px;padding-left:18px;color:#4b5f55;font-size:13px;line-height:1.7">';

        foreach ($items as $item) {
            $html .= '<li style="margin:0 0 6px">'.$item.'</li>';
        }

        return $html.'</ul>';
    }

    /** The promotional block every email carries, with its own call to action. */
    private function promo(string $title, string $body, string $cta): string
    {
        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 18px;background-color:#f4faf6;border-radius:12px">'
            .'<tr><td style="padding:18px 20px">'
            .'<div style="margin:0 0 6px;color:#0b3d2c;font-size:14px;font-weight:700">'.$title.'</div>'
            .'<p style="margin:0 0 14px;color:#4b5f55;font-size:13px;line-height:1.6">'.$body.'</p>'
            .'<table role="presentation" cellpadding="0" cellspacing="0"><tr>'
            .'<td style="background-color:#21a976;border-radius:8px;padding:11px 20px">'
            .'<a href="{{site_url}}" style="color:#ffffff;font-size:14px;font-weight:700;text-decoration:none">'.$cta.'</a>'
            .'</td></tr></table>'
            .'</td></tr></table>';
    }

    /**
     * Welcome email body: three ways to earn, one button, and their own code.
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
     * Referral signup body: the new member's public identity and what the
     * referrer earns next.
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
