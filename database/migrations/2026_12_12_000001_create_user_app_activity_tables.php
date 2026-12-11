<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who is using the app, on what, and when.
 *
 * Three shapes, because they answer three different questions and a single
 * request log would answer none of them cheaply:
 *
 *   - `user_app_sessions` — one row per member per platform. "Has this member
 *     ever used the mobile build?" and "when were they last seen there?".
 *     The unique (user, platform) index is what makes the upsert safe.
 *   - `user_app_daily` — one row per member per day per platform, which is what
 *     daily/weekly/monthly active users are counted from. Keeping the day in
 *     the key means the console can group by date without scanning a log.
 *   - `user_login_events` — an append-only record of sign-ins, with the method
 *     (password, social, two-factor) and the platform the sign-in came from.
 *     Login counts cannot be derived from sessions: a member can sign in many
 *     times on the same phone.
 *
 * `platform` is one of android, ios, mobile (the app, OS not reported), web,
 * desktop or unknown — see App\Features\AppUsage\Application\ClientProfile for
 * how a request is classified. `app_version` is the build string when the
 * client sends one, so a release can be watched rolling out.
 *
 * Relationships:
 *   - user_id -> users.id (cascade delete, in all three tables)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_app_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('platform', 16);
            $table->string('app_version', 24)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');
            $table->timestamps();

            $table->unique(['user_id', 'platform']);
            $table->index(['platform', 'last_seen_at']);
        });

        Schema::create('user_app_daily', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('activity_date');
            $table->string('platform', 16);
            $table->string('app_version', 24)->nullable();
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');
            $table->timestamps();

            $table->unique(['user_id', 'activity_date', 'platform']);
            $table->index(['activity_date', 'platform']);
        });

        Schema::create('user_login_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('platform', 16)->default('unknown');
            $table->string('method', 24)->default('password');
            $table->string('app_version', 24)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
            $table->index(['created_at', 'platform']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_login_events');
        Schema::dropIfExists('user_app_daily');
        Schema::dropIfExists('user_app_sessions');
    }
};
