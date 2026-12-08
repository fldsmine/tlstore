<?php

namespace App\Models;

use App\Application\Money\CurrencyMinorUnits;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A member's one-time free-trial voucher for a package add-on.
 *
 * It is not money: it cannot be spent, transferred or sold. It is redeemed for
 * a trial entitlement of `trial_days`, and its `amount_minor` is only what that
 * trial is worth — the discounted price pro-rated to the term, so the member
 * can see the value they are getting.
 *
 * The unique (user_id, package_addon_id) index is the one-time rule: renewing a
 * subscription never creates a second credit.
 */
class UserPackageAddonCredit extends Model
{
    public const STATUS_AVAILABLE = 'available';
    public const STATUS_USED = 'used';
    public const STATUS_CLEARED = 'cleared';

    /** What each status means to an admin reading the console. */
    public const STATUS_LABELS = [
        self::STATUS_AVAILABLE => 'Available',
        self::STATUS_USED => 'Trial started',
        self::STATUS_CLEARED => 'Cleared by purchase',
    ];

    protected $fillable = [
        'user_id', 'package_addon_id', 'user_subscription_id', 'user_package_addon_id',
        'amount_minor', 'currency', 'trial_days', 'status', 'granted_at', 'used_at',
    ];

    protected $casts = [
        'amount_minor' => 'integer',
        'trial_days' => 'integer',
        'granted_at' => 'datetime',
        'used_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function addon(): BelongsTo
    {
        return $this->belongsTo(PackageAddon::class, 'package_addon_id');
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(UserSubscription::class, 'user_subscription_id');
    }

    /** The entitlement the credit bought, once it has been redeemed. */
    public function entitlement(): BelongsTo
    {
        return $this->belongsTo(UserPackageAddon::class, 'user_package_addon_id');
    }

    public function scopeAvailable(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_AVAILABLE);
    }

    public function isAvailable(): bool
    {
        return $this->status === self::STATUS_AVAILABLE;
    }

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? ucfirst((string) $this->status);
    }

    /** The voucher's worth, e.g. "$1.75". */
    public function valueLabel(): string
    {
        $currency = strtoupper((string) $this->currency);
        $amount = CurrencyMinorUnits::fromMinor((int) $this->amount_minor, $currency);

        return number_format($amount, CurrencyMinorUnits::precision($currency)).' '.$currency;
    }
}
