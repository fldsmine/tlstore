<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * sponsored_task_submissions
 *
 * One row per member per sponsored task: the attempt, its proof and the
 * decision. The unique (task, user) index is what makes "only once" true even
 * when two requests arrive together.
 *
 * Time tracking is deliberately stored twice:
 *   - `opened_at` is stamped by the server when the member opens the task, so
 *     it cannot be back-dated by a client;
 *   - `spent_seconds` is what the approval rule reads, and it is the server's
 *     elapsed time whenever `opened_at` exists, falling back to the client's
 *     self-reported time only when the open call never arrived.
 *
 * `reward_minor`/`reward_currency` are the task's reward at submission time, so
 * editing the task afterwards cannot change what a waiting proof is worth.
 * `awarded_minor`/`awarded_currency` record what the bonus wallet actually
 * received after the wallet-currency conversion.
 *
 * Relationships:
 *   - sponsored_task_id -> sponsored_tasks.id
 *   - user_id           -> users.id
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sponsored_task_submissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sponsored_task_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('status', 24)->default('opened')->index();
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('proof_uploaded_at')->nullable();
            $table->unsignedInteger('spent_seconds')->nullable();
            $table->string('proof_path', 255)->nullable();
            $table->unsignedBigInteger('reward_minor')->default(0);
            $table->char('reward_currency', 3)->default('USD');
            $table->unsignedBigInteger('awarded_minor')->nullable();
            $table->char('awarded_currency', 3)->nullable();
            $table->string('decision_code', 48)->nullable();
            $table->string('decision_reason', 191)->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->unique(['sponsored_task_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sponsored_task_submissions');
    }
};
