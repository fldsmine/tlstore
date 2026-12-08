<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The days the review and ad-share boards close.
 *
 * A holiday is one of three things:
 *   - a weekday that repeats every week  (`weekday` set, no date);
 *   - a single date                      (`observed_on` set, `recurs_annually` false);
 *   - a date that comes round every year (`observed_on` set, `recurs_annually` true).
 *
 * `name` and `note` are what the day stands for, and reach the member inside the
 * composed message. The message template, the resume time and the master switch
 * live in `system_settings` (`holidays.*`), so copy can change without a deploy.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('holidays', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120);
            // What the day stands for, shown to the member under the headline.
            $table->string('note', 500)->nullable();
            // 0 = Sunday … 6 = Saturday, for the "every week" kind.
            $table->unsignedTinyInteger('weekday')->nullable();
            $table->date('observed_on')->nullable();
            $table->boolean('recurs_annually')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['is_active', 'weekday']);
            $table->index(['is_active', 'observed_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('holidays');
    }
};
