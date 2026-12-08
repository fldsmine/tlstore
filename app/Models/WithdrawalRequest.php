<?php

namespace App\Models;

use App\Enums\WithdrawalRequestStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class WithdrawalRequest extends Model
{
    use TrustLensMorphMap;

    protected $table = 'withdrawal_requests';
    protected $fillable = [
        'user_id', 'wallet_id', 'user_subscription_id', 'package_withdrawal_terms_snapshot', 'withdrawal_option_id', 'amount_minor', 'fee_minor', 'currency',
        'payout_details', 'status', 'idempotency_key', 'provider_reference', 'processed_by',
        'failure_reason', 'requested_at', 'processed_at', 'processed_by_admin_id',
        'auto_provider', 'auto_pay_status', 'auto_pay_reference', 'auto_pay_message',
        'auto_pay_attempted_at', 'auto_pay_attempts',
    ];
    protected $casts = [
        'amount_minor' => 'integer',
        'fee_minor' => 'integer',
        'payout_details' => 'array',
        'package_withdrawal_terms_snapshot' => 'array',
        'status' => WithdrawalRequestStatus::class,
        'requested_at' => 'datetime',
        'processed_at' => 'datetime',
        'auto_pay_attempted_at' => 'datetime',
        'auto_pay_attempts' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class);
    }

    public function option(): BelongsTo
    {
        return $this->belongsTo(WithdrawalOption::class, 'withdrawal_option_id');
    }

    public function userSubscription(): BelongsTo
    {
        return $this->belongsTo(UserSubscription::class, 'user_subscription_id');
    }

    public function processor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'processed_by');
    }

    public function processedByAdmin(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'processed_by_admin_id');
    }

    public function ledgerEntries(): MorphMany
    {
        return $this->morphMany(LedgerEntry::class, 'source');
    }
}
