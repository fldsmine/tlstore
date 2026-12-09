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
    private const SEEDED_COLORS = ['group_a' => '145A3D', 'group_b' => 'CA761D', 'group_c' => '4B73C4'];

    public function up(): void
    {
        Schema::table('subscription_groups', function (Blueprint $table): void {
            $table->string('color_tag', 10)->default('145A3D')->after('description');
        });

        // Update table with hints.
        foreach (self::SEEDED_COLORS as $key => $color) {
            DB::table('subscription_groups')
                ->where('group_key', $key)
                ->update(['color_tag' => $color, 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        Schema::table('subscription_groups', function (Blueprint $table): void {
            $table->dropColumn('color_tag');
        });
    }
};
