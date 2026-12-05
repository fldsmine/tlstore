<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Gives every package an availability state the admin console can set.
 *
 * `restocked` is the normal sale (no notice in the app), `limited` warns buyers
 * that the package is running short without blocking them, and `sold_out` keeps
 * the card visible but refuses the purchase. This replaces the one-off boolean
 * `is_locked` drafted earlier in the same release: an installation that already
 * ran that draft has its locked rows turned into `sold_out` and the boolean
 * dropped, so both orders converge on the same schema.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscription_plans', function (Blueprint $table) {
            $table->string('status', 16)->default('restocked')->after('is_active');
            $table->index(['is_active', 'status']);
        });

        if (Schema::hasColumn('subscription_plans', 'is_locked')) {
            DB::table('subscription_plans')
                ->where('is_locked', true)
                ->update(['status' => 'sold_out']);

            Schema::table('subscription_plans', function (Blueprint $table) {
                $table->dropIndex(['is_active', 'is_locked']);
                $table->dropColumn('is_locked');
            });
        }
    }

    public function down(): void
    {
        Schema::table('subscription_plans', function (Blueprint $table) {
            $table->dropIndex(['is_active', 'status']);
            $table->dropColumn('status');
        });
    }
};
