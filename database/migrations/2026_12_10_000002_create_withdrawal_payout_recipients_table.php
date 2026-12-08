<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The provider-side payee behind a member's bank details.
 *
 * Bachs pays out from an account's *own* balance to that account holder's
 * verified destination, so a platform paying its members runs the Bachs Connect
 * flow once per member payee: create a recipient account (`acct_…`), register
 * their bank account as that account's payout destination (`pd_…`), fund it with
 * a transfer and pay out from it. Onboarding is therefore the expensive part,
 * and it must not repeat on every withdrawal.
 *
 * One row per member + bank account, so a member who changes bank re-registers
 * while their usual account keeps its cached ids:
 *
 *   external_account_id  the provider's recipient account (`acct_…`);
 *   destination_id       the provider's payout destination (`pd_…`);
 *   status               active | pending | failed — `pending` means the
 *                        provider is still reviewing the recipient (its
 *                        `payouts` capability is not active yet);
 *   failure_reason       the provider's refusal, verbatim;
 *   payload              the last registration response, for support.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('withdrawal_payout_recipients', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 32);
            $table->char('currency', 3)->default('NGN');
            $table->string('bank_code', 16);
            $table->string('account_number', 32);
            $table->string('account_name', 191)->nullable();
            $table->string('external_account_id', 191)->nullable();
            $table->string('destination_id', 191)->nullable();
            $table->string('status', 24)->default('pending');
            $table->text('failure_reason')->nullable();
            $table->json('payload')->nullable();
            $table->timestamp('registered_at')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();

            $table->unique(
                ['provider', 'user_id', 'currency', 'bank_code', 'account_number'],
                'withdrawal_payout_recipient_unique',
            );
            $table->index(['status', 'provider']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('withdrawal_payout_recipients');
    }
};
