<?php

declare(strict_types=1);

namespace App\Application\Actions\Identity;

use App\Models\Notification;
use App\Models\ReferralCode;
use App\Models\User;

/**
 * The two emails a brand-new account produces.
 *
 * Both are ordinary `notifications` rows, so the observer that already sends
 * push and email for every other event delivers them too — the difference is
 * only in what may silence them:
 *
 * - **welcome** is onboarding, not optional marketing. It ignores the member's
 *   per-category preferences ({@see Notification::bypassesPreferences()}); the
 *   template's `email_status`/`firebase_status` switches and the platform-wide
 *   channel switches still decide whether each channel goes out. Without this a
 *   member who registers without giving consent would never receive the one
 *   email that tells them how the platform works.
 * - **referral_signup** is an optional update for the member whose code was
 *   used, so it respects their `referrals` notification preference like every
 *   other event. The signup and the attribution are recorded either way.
 *
 * Both are written with `firstOrCreate` on a deterministic key, so a retried
 * registration cannot email the same person twice.
 */
final class NotifyNewRegistration
{
    /**
     * Create the welcome inbox message, and the referral notice for the referrer.
     *
     * `$referrerCode` is the code the new account was created with (null for a
     * plain or social signup); `$newUserCode` is the account's own code, which
     * the welcome mail prints so the member can start inviting straight away.
     */
    public function handle(User $user, ?ReferralCode $referrerCode = null, ?ReferralCode $newUserCode = null): void
    {
        $this->welcome($user, $newUserCode);

        if ($referrerCode !== null) {
            $this->referralSignup($user, $referrerCode);
        }
    }

    private function welcome(User $user, ?ReferralCode $ownCode): void
    {
        $code = $ownCode?->code ?? ReferralCode::query()->where('user_id', $user->id)->value('code');

        Notification::query()->firstOrCreate(
            ['notification_key' => 'welcome:user:'.$user->id],
            [
                'user_id' => $user->id,
                'type' => 'welcome',
                'title' => 'Welcome to '.config('app.name', 'TLStore'),
                'body' => 'Your account is ready. Review apps, share sponsored posts and invite friends to start earning.',
                'data' => [
                    'fullname' => $user->full_name,
                    'username' => $user->username,
                    'referral_code' => (string) $code,
                ],
            ],
        );
    }

    private function referralSignup(User $user, ReferralCode $referrerCode): void
    {
        $referrer = $referrerCode->user;

        // A deleted account has nobody to notify, and a code cannot belong to the
        // account that just used it; both are cheap guards against a stray row.
        if (! $referrer || $referrer->trashed() || $referrer->id === $user->id) {
            return;
        }

        Notification::query()->firstOrCreate(
            ['notification_key' => 'referral-signup:'.$user->id],
            [
                'user_id' => $referrer->id,
                'type' => 'referral_signup',
                'title' => ($user->username ?: $user->full_name).' joined with your referral code',
                'body' => ($user->full_name ?: $user->username).' created an account with your referral code '.$referrerCode->code.'.',
                'data' => [
                    'referrer_name' => $referrer->full_name,
                    'referred_name' => $user->full_name ?: $user->username,
                    'referred_username' => $user->username,
                    'referral_code' => $referrerCode->code,
                    'joined_at' => now()->toFormattedDateString(),
                ],
            ],
        );
    }
}
