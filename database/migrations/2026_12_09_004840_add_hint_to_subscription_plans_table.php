<?php


use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Add hints to subscription package plan.
 *
 */
return new class extends Migration
{
    /** The six packages, by key:  */
    private const SEEDED_HINTS = ['market-lite' => 'Freebes point', 'market-premium' => 'Starters level', 'market-gold' => 'Earn more as you share', 'review-google-play-4m' => 'Enable you review android apps', 'review-samsung-store-4m' => 'Allows access to galaxy apps', 'review-apple-store-4m' => 'Review any apple app'];

    public function up(): void
    {
        Schema::table('subscription_plans', function (Blueprint $table): void {
            $table->string('hints', 100)->nullable()->after('tier_key');
        });

        // Update table with hints.
        foreach (self::SEEDED_HINTS as $key => $hint) {
            DB::table('subscription_plans')
                ->where('plan_key', $key)
                ->whereNull('hints')
                ->update(['hints' => $hint, 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        Schema::table('subscription_plans', function (Blueprint $table): void {
            $table->dropColumn('hints');
        });
    }
};
