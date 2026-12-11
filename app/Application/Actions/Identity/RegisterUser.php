<?php

namespace App\Application\Actions\Identity;

use App\Enums\WalletType;
use App\Models\Country;
use App\Models\ReferralCode;
use App\Models\ReferralAttribution;
use App\Models\User;
use App\Models\UserNotificationPreference;
use App\Models\Wallet;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class RegisterUser
{
    public function __construct(private readonly NotifyNewRegistration $notifications) {}

    public function handle(array $data): User
    {
        return DB::transaction(function () use ($data): User {
            $country = Country::query()->where('code', strtoupper($data['country_code']))->where('is_available', true)->firstOrFail();
            $referrerCode = null;
            if (! empty($data['referral_code'])) {
                $referrerCode = ReferralCode::query()->where('code', strtoupper($data['referral_code']))
                    ->where('status', 'active')->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                    ->first();
                if (! $referrerCode) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['referral_code' => 'The referral code is invalid or expired.']);
                }
            }

            $user = User::query()->create([
                'full_name' => $data['full_name'],
                'username' => $data['username'],
                'email' => $data['email'],
                'phone' => $data['phone'] ?? null,
                'password' => $data['password'],
                'country_code' => $country->code,
                'preferred_currency' => $data['preferred_currency'] ?? $country->default_currency ?? 'USD',
                'wallet_currency' => config('trustlens.default_currency') ?? strtoupper($data['preferred_currency'] ?? $country->default_currency ?? 'USD'),
                'role' => 'reviewer',
                'status' => 'active',
            ]);

            // Optional product notification consent applies to non-essential
            // categories. Account and security messages remain governed by the
            // platform's required account-notification policy.
            $consent = (bool) ($data['notifications_consent'] ?? false);
            foreach (['reviews', 'ad_shares', 'payments', 'withdrawals', 'referrals', 'system'] as $category) {
                UserNotificationPreference::query()->create([
                    'user_id' => $user->id,
                    'category' => $category,
                    'push_enabled' => $consent,
                    'email_enabled' => $consent,
                ]);
            }

            foreach (WalletType::accountWalletTypes() as $type) {
                Wallet::query()->create([
                    'user_id' => $user->id,
                    'wallet_type' => $type,
                    'currency' => $user->wallet_currency,
                ]);
            }

            $ownCode = ReferralCode::query()->create([
                'user_id' => $user->id,
                'code' => Str::upper(Str::random(5)),
                'status' => 'active',
            ]);

            if ($referrerCode) {
                ReferralAttribution::query()->create([
                    'referral_code_id' => $referrerCode->id,
                    'referrer_user_id' => $referrerCode->user_id,
                    'referred_user_id' => $user->id,
                    'status' => 'attributed',
                    'attributed_at' => now(),
                ]);
            }

            // Welcome mail for the new member, and the referral notice for the
            // member whose code was used. Both are notification rows: the
            // observer owns channel selection, template switches and delivery
            // records, and it fences its own failures so registration succeeds
            // even when the mail provider is down.
            $this->notifications->handle($user, $referrerCode, $ownCode);

            return $user;
        });
    }
}
