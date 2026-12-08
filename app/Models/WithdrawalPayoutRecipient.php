<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A provider-side payee for one member's bank account.
 *
 * Onboarding a payee costs several calls (recipient account, identity,
 * destination review), so the ids are cached here and reused by every later
 * withdrawal to the same bank account. A member who changes bank gets a new row,
 * which keeps the old account reachable for support.
 */
class WithdrawalPayoutRecipient extends Model
{
    protected $table = 'withdrawal_payout_recipients';

    protected $fillable = [
        'user_id', 'provider', 'currency', 'bank_code', 'account_number', 'account_name',
        'external_account_id', 'destination_id', 'status', 'failure_reason', 'payload',
        'registered_at', 'last_used_at',
    ];

    protected $casts = [
        'payload' => 'array',
        'registered_at' => 'datetime',
        'last_used_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Registered and usable at the provider: no onboarding needed. */
    public function isUsable(): bool
    {
        return $this->status === 'active'
            && is_string($this->external_account_id) && $this->external_account_id !== ''
            && is_string($this->destination_id) && $this->destination_id !== '';
    }
}
