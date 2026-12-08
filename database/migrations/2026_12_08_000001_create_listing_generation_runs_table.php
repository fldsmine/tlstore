<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per "generate with this agent" press in the admin console.
 *
 * The console queues `listings:generate`, so the press has to be recorded
 * before the work starts: the row is what the page polls, what carries the
 * console output back to the administrator, and what the audit trail points at.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('listing_generation_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->string('agent', 64);
            // The exact knobs the button sent to `listings:generate`.
            $table->unsignedTinyInteger('count')->default(1);
            $table->boolean('download_images')->default(true);
            $table->boolean('require_images')->default(false);
            $table->boolean('dry_run')->default(false);
            $table->string('status', 16)->default('queued');
            $table->unsignedSmallInteger('exit_code')->nullable();
            $table->longText('output')->nullable();
            // The one line worth showing in the table (the command's last word).
            $table->string('message', 500)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['agent', 'status']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('listing_generation_runs');
    }
};
