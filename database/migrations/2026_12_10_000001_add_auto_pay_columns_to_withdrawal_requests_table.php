<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What happened when the console tried to pay a withdrawal automatically.
 *
 * `provider_reference` already holds the provider's payout id once a request is
 * paid, so it is reused for auto-payouts. These columns keep the rest of the
 * story on the request itself, where an operator reads it:
 *
 *   auto_provider        which provider the attempt went to (`bachs`);
 *   auto_pay_status      the provider's answer: accepted, completed, failed or
 *                        pending_review (a recipient the provider still has to
 *                        approve);
 *   auto_pay_reference   the provider's own payout id, kept even when the
 *                        attempt failed after the payout was created;
 *   auto_pay_message     the provider's last words, verbatim and truncated;
 *   auto_pay_attempted_at / auto_pay_attempts
 *                        when, and how many times, it has been tried, so a
 *                        retry is visible instead of silent.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('withdrawal_requests', function (Blueprint $table): void {
            $table->string('auto_provider', 32)->nullable()->after('processed_by_admin_id');
            $table->string('auto_pay_status', 24)->nullable()->after('auto_provider');
            $table->string('auto_pay_reference', 191)->nullable()->after('auto_pay_status');
            $table->text('auto_pay_message')->nullable()->after('auto_pay_reference');
            $table->timestamp('auto_pay_attempted_at')->nullable()->after('auto_pay_message');
            $table->unsignedSmallInteger('auto_pay_attempts')->default(0)->after('auto_pay_attempted_at');

            $table->index(['status', 'auto_provider'], 'withdrawal_status_auto_provider_idx');
        });
    }

    public function down(): void
    {
        Schema::table('withdrawal_requests', function (Blueprint $table): void {
            $table->dropIndex('withdrawal_status_auto_provider_idx');
            $table->dropColumn([
                'auto_provider',
                'auto_pay_status',
                'auto_pay_reference',
                'auto_pay_message',
                'auto_pay_attempted_at',
                'auto_pay_attempts',
            ]);
        });
    }
};
