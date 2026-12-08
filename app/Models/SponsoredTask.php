<?php

namespace App\Models;

use App\Application\Money\CurrencyMinorUnits;
use App\Application\Support\Media;
use App\Enums\SponsoredTaskStatus;
use App\Enums\SponsoredTaskType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A platform-run share task.
 *
 * The feed reads `publishedToday()`: live tasks whose `publish_date` is today.
 * That is the whole "today only" rule — a task created yesterday simply stops
 * matching, so nothing has to expire it.
 */
class SponsoredTask extends Model
{
    use SoftDeletes;

    protected $appends = ['currency_minor_units'];

    protected $fillable = [
        'title', 'task_type', 'instruction', 'share_message', 'share_image',
        'task_url', 'currency', 'task_reward', 'total_share', 'maximum_share',
        'publish_date', 'status',
    ];

    protected $casts = [
        'status' => SponsoredTaskStatus::class,
        'task_reward' => 'decimal:2',
        'total_share' => 'integer',
        'maximum_share' => 'integer',
        'publish_date' => 'date',
    ];

    public function submissions(): HasMany
    {
        return $this->hasMany(SponsoredTaskSubmission::class);
    }

    /** Live tasks published on the given day (today by default). */
    public function scopePublishedOn(Builder $query, ?\DateTimeInterface $date = null): Builder
    {
        return $query->whereDate('publish_date', ($date ?? now())->format('Y-m-d'));
    }

    public function scopeLive(Builder $query): Builder
    {
        return $query->where('status', SponsoredTaskStatus::Active->value);
    }

    /** Tasks that still accept members: no cap, or slots left. */
    public function scopeWithSlots(Builder $query): Builder
    {
        return $query->where(static function (Builder $inner): void {
            $inner->whereNull('maximum_share')
                ->orWhereColumn('total_share', '<', 'maximum_share');
        });
    }

    public function isOpen(): bool
    {
        return $this->status instanceof SponsoredTaskStatus && $this->status->isLive()
            && ($this->maximum_share === null || (int) $this->total_share < (int) $this->maximum_share);
    }

    public function type(): SponsoredTaskType
    {
        return SponsoredTaskType::tryFromLabel((string) $this->task_type);
    }

    public function getCurrencyAttribute(?string $value): string
    {
        $currency = strtoupper(trim((string) $value));

        return $currency !== '' ? $currency : 'USD';
    }

    public function setCurrencyAttribute(?string $value): void
    {
        $currency = strtoupper(trim((string) $value));
        $this->attributes['currency'] = $currency !== '' ? $currency : 'USD';
    }

    /** Absolute URL of the share image, for the app and the console drawer. */
    public function getShareImageUrlAttribute(): ?string
    {
        return Media::url($this->getRawOriginal('share_image'));
    }

    public function getCurrencyMinorUnitsAttribute(): int
    {
        return CurrencyMinorUnits::precision($this->currency ?: 'USD');
    }

    /** The reward as a minor-unit amount in the task's own currency. */
    public function rewardMinor(): int
    {
        return CurrencyMinorUnits::toMinor($this->task_reward, $this->currency);
    }

    /** Proofs that still owe the member a verdict. */
    public function undecidedSubmissions(): HasMany
    {
        return $this->submissions()->whereIn('status', [
            SponsoredTaskSubmission::STATUS_OPENED,
            SponsoredTaskSubmission::STATUS_PENDING,
        ]);
    }

    /**
     * A task with participants is never hard-deleted: the submissions and the
     * ledger entries that reference them are the record of who was paid. The
     * console only ever soft-deletes, but `forceDelete()` must not slip past it.
     */
    protected static function booted(): void
    {
        static::deleting(static function (SponsoredTask $task): bool {
            if ($task->isForceDeleting() && $task->submissions()->exists()) {
                return false;
            }

            return true;
        });
    }
}
