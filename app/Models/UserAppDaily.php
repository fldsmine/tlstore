<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One member, one day, one platform.
 *
 * The row exists so "active users" can be counted per day without a request
 * log: `count(distinct user_id)` over a date range is daily/weekly/monthly
 * active users, and grouping by `activity_date` gives the trend line.
 */
class UserAppDaily extends Model
{
    protected $table = 'user_app_daily';

    protected $fillable = [
        'user_id', 'activity_date', 'platform', 'app_version', 'first_seen_at', 'last_seen_at',
    ];

    protected $casts = [
        'activity_date' => 'date',
        'first_seen_at' => 'datetime',
        'last_seen_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
