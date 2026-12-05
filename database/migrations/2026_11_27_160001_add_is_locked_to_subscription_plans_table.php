<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lets an administrator park a package without retiring it.
 *
 * A locked plan stays in the catalog — the app keeps showing the card so the
 * member can compare tiers — but checkout refuses it and
 * `SubscriptionsScreen` answers with "choose another package" instead of
 * opening the purchase sheet. `is_active` keeps its own meaning (the plan is
 * published at all), so locking never hides a package from existing members.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscription_plans', function (Blueprint $table) {
            $table->boolean('is_locked')->default(false)->after('is_active');
            $table->index(['is_active', 'is_locked']);
        });
    }

    public function down(): void
    {
        Schema::table('subscription_plans', function (Blueprint $table) {
            $table->dropIndex(['is_active', 'is_locked']);
            $table->dropColumn('is_locked');
        });
    }
};
