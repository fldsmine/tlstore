<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * user_package_addon_credits
 *
 * The one-time free-trial voucher a member receives when they join a plan that
 * carries a package add-on. It is **not** money: it cannot be spent, sold or
 * transferred, and the amount is only what the trial is worth
 * (discounted price ÷ term × trial days) so the member can see the value.
 *
 * The unique (user_id, package_addon_id) index *is* the one-time rule: there is
 * never a second credit for the same add-on, however often the member renews.
 *
 * status:
 *   available — granted, not used yet
 *   used      — redeemed for a trial entitlement (`user_package_addon_id`)
 *   cleared   — forfeited because the member bought the add-on directly
 *
 * trial_days is frozen at grant time, so editing the add-on later cannot
 * lengthen or shorten a credit that already exists.
 *
 * Relationships:
 *   - user_id               -> users.id (cascade delete)
 *   - package_addon_id      -> package_addons.id (restrict delete)
 *   - user_subscription_id  -> user_subscriptions.id (null on delete)
 *   - user_package_addon_id -> user_package_addons.id (null on delete)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_package_addon_credits', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('package_addon_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_subscription_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_package_addon_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('amount_minor')->default(0);
            $table->char('currency', 3)->default('USD');
            $table->unsignedSmallInteger('trial_days');
            $table->string('status', 24)->default('available');
            $table->timestamp('granted_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'package_addon_id'], 'user_package_addon_credit_once');
            $table->index(['package_addon_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_package_addon_credits');
    }
};
