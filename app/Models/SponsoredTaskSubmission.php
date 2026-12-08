<?php

namespace App\Models;

use App\Application\Money\CurrencyMinorUnits;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * One member's attempt at a sponsored task.
 *
 * `status` moves opened -> pending -> approved|rejected. A rejection is final:
 * the member cannot try the same task twice, which is the point of the unique
 * (task, user) index on the table.
 */
class SponsoredTaskSubmission extends Model
{
    public const STATUS_OPENED = 'opened';
    public const STATUS_PENDING = 'pending';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';

    /** The label the console and the API use for each status. */
    public const STATUS_LABELS = [
        self::STATUS_OPENED => 'Opened',
        self::STATUS_PENDING => 'Awaiting review',
        self::STATUS_APPROVED => 'Approved',
        self::STATUS_REJECTED => 'Rejected',
    ];

    protected $fillable = [
        'sponsored_task_id', 'user_id', 'status', 'opened_at', 'proof_uploaded_at',
        'spent_seconds', 'proof_path', 'reward_minor', 'reward_currency',
        'awarded_minor', 'awarded_currency', 'decision_code', 'decision_reason',
        'decided_at',
    ];

    protected $casts = [
        'opened_at' => 'datetime',
        'proof_uploaded_at' => 'datetime',
        'decided_at' => 'datetime',
        'spent_seconds' => 'integer',
        'reward_minor' => 'integer',
        'awarded_minor' => 'integer',
    ];

    public function task(): BelongsTo
    {
        return $this->belongsTo(SponsoredTask::class, 'sponsored_task_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Proofs waiting for the auto-approver. */
    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PENDING);
    }

    /**
     * Proofs nobody has decided yet: the member opened the page (or uploaded a
     * proof) and the verdict is still owed to them.
     */
    public function scopeAwaitingDecision(Builder $query): Builder
    {
        return $query->whereIn('status', [self::STATUS_OPENED, self::STATUS_PENDING]);
    }

    /** @return array<string, string> */
    public static function statusOptions(): array
    {
        return self::STATUS_LABELS;
    }

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? Str::headline((string) $this->status);
    }

    /** Badge tone used by the admin console: muted, gold, green or red. */
    public function statusTone(): string
    {
        return match ($this->status) {
            self::STATUS_PENDING => 'gold',
            self::STATUS_APPROVED => 'green',
            self::STATUS_REJECTED => 'red',
            default => 'muted',
        };
    }

    /** Is this proof still waiting for a verdict (manual or automatic)? */
    public function awaitsDecision(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    /**
     * Time on the task in words: "6m 20s". `opened_at` alone earns a dash —
     * the member never uploaded a proof, so there is nothing to measure.
     */
    public function spentLabel(): string
    {
        if ($this->spent_seconds === null) {
            return '—';
        }

        $total = max(0, (int) $this->spent_seconds);
        $minutes = intdiv($total, 60);
        $seconds = $total % 60;

        return $minutes > 0 ? $minutes.'m '.$seconds.'s' : $seconds.'s';
    }

    /** The reward as it is offered to the member, in the task's currency. */
    public function rewardLabel(): string
    {
        $currency = strtoupper((string) $this->reward_currency);
        $amount = CurrencyMinorUnits::fromMinor((int) $this->reward_minor, $currency);

        return number_format($amount, CurrencyMinorUnits::precision($currency)).' '.$currency;
    }

    /** What the bonus wallet actually received, after the conversion. */
    public function awardedLabel(): string
    {
        if ($this->awarded_minor === null) {
            return '—';
        }

        $currency = strtoupper((string) ($this->awarded_currency ?: $this->reward_currency));
        $amount = CurrencyMinorUnits::fromMinor((int) $this->awarded_minor, $currency);

        return number_format($amount, CurrencyMinorUnits::precision($currency)).' '.$currency;
    }
}
