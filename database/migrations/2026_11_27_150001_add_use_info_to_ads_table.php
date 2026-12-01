<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lets an ad carry its own task guide.
 *
 * When `use_info` is on, the mobile app shows `description` verbatim as the
 * "How to do this" block for the share task instead of the four steps the app
 * composes itself.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ads', function (Blueprint $table) {
            $table->boolean('use_info')->default(false)->after('description');
        });
    }

    public function down(): void
    {
        Schema::table('ads', function (Blueprint $table) {
            $table->dropColumn('use_info');
        });
    }
};
