<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ExchangeRateSnapshot extends Model
{
    protected $table = 'exchange_rate_snapshots';
    protected $fillable = [
        'base_currency', 'quote_currency', 'rate', 'source', 'is_fallback', 'fetched_at', 'source_published_at',
        'note', 'updated_by_admin_id',
    ];
    protected $casts = [
        'rate' => 'decimal:12',
        'is_fallback' => 'boolean',
        'fetched_at' => 'datetime',
        'source_published_at' => 'datetime',
    ];

    public function updatedByAdmin(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'updated_by_admin_id');
    }

    public function isManual(): bool
    {
        return $this->source === (string) config('exchange_rates.manual_source', 'manual_admin');
    }
}
