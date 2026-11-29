<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('exchange_rate_snapshots', function (Blueprint $table): void {
            // Operator note attached to a manual override ("bank rate 1,510").
            $table->string('note', 191)->nullable()->after('is_fallback');
            // Who typed the manual rate. Null for live/seed rows.
            $table->unsignedBigInteger('updated_by_admin_id')->nullable()->after('note');
            $table->index(['source', 'fetched_at'], 'fx_source_fetched_idx');
        });
    }

    public function down(): void
    {
        Schema::table('exchange_rate_snapshots', function (Blueprint $table): void {
            $table->dropIndex('fx_source_fetched_idx');
            $table->dropColumn(['note', 'updated_by_admin_id']);
        });
    }
};
