<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Free-trial length on a package add-on.
 *
 * `trial_days` is how long the one-time free trial lasts for a member who joins
 * the add-on's plan. 0 (the default) means the add-on offers no trial, which is
 * how every add-on behaved before this column existed.
 *
 * The credit the member receives is derived, never stored here:
 *
 *     credit = discounted payable price ÷ add-on term in days × trial days
 *
 * See docs/package-addon-trials.md.
 */
return new class extends Migration
{
    /** The three shipping proxies, by key: Playstore, Galaxy, Apple. */
    private const SEEDED_TRIALS = ['playstore' => 7, 'galaxy' => 10, 'apple' => 10];

    public function up(): void
    {
        Schema::table('package_addons', function (Blueprint $table): void {
            $table->unsignedSmallInteger('trial_days')->default(0)->after('duration_count');
        });

        // Existing installs already carry the three add-ons, so their trial
        // length is set here rather than only in the seeder. A row an admin has
        // already configured is left alone.
        foreach (self::SEEDED_TRIALS as $key => $days) {
            DB::table('package_addons')
                ->where('addon_key', $key)
                ->where('trial_days', 0)
                ->update(['trial_days' => $days, 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        Schema::table('package_addons', function (Blueprint $table): void {
            $table->dropColumn('trial_days');
        });
    }
};
