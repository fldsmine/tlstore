<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * sponsored_tasks
 *
 * A paid social-share task the platform runs itself. Unlike an ad campaign it
 * belongs to no advertiser and needs no subscription: any registered member may
 * do it and be paid into the bonus wallet.
 *
 * `publish_date` is the day the task is offered. The feed only answers with the
 * tasks published today, so yesterday's task retires itself — no scheduler and
 * no cleanup job. `total_share` counts approved proofs; `maximum_share` (null
 * means no cap) stops a task after N members.
 *
 * Relationships:
 *   - sponsored_task_submissions.sponsored_task_id -> sponsored_tasks.id
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sponsored_tasks', function (Blueprint $table) {
            $table->id();
            $table->string('title', 180);
            $table->string('task_type', 32)->default('facebook');
            $table->text('instruction')->nullable();
            $table->text('share_message')->nullable();
            $table->string('share_image', 255)->nullable();
            $table->string('task_url', 2048)->nullable();
            $table->char('currency', 3)->default('USD');
            $table->decimal('task_reward', 12, 2)->default(0);
            $table->unsignedBigInteger('total_share')->default(0);
            $table->unsignedInteger('maximum_share')->nullable();
            $table->date('publish_date')->index();
            $table->string('status', 24)->default('draft')->index();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sponsored_tasks');
    }
};
