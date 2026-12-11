<?php


use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Add hints to subscription_groups.
 *
 */
return new class extends Migration
{
    /** The six packages, by key:  */
    private const SEEDED_HINTS = ['group_a' => 'Monthly withdrawal', 'group_b' => 'Weekly withdrawal', 'group_c' => 'Bi weekly withdrawal'];

    public function up(): void
    {
        Schema::table('subscription_groups', function (Blueprint $table): void {
            $table->string('hints', 100)->nullable()->after('description');
        });

        // Update table with hints.
        foreach (self::SEEDED_HINTS as $key => $hint) {
            DB::table('subscription_groups')
                ->where('group_key', $key)
                ->update(['hints' => $hint, 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        Schema::table('subscription_groups', function (Blueprint $table): void {
            $table->dropColumn('hints');
        });
    }
};
