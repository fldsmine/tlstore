<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marks an entitlement as a free trial and links it to the credit it was
 * redeemed from.
 *
 * The row keeps `status = 'active'` so every existing check (the review
 * auto-approval, the addon-check endpoint, the add-ons list) keeps working
 * untouched; `is_trial` is what lets the app and the admins tell a trial apart
 * from a paid term.
 *
 * `trial_credit_id` is a plain column with an index rather than a foreign key:
 * SQLite cannot add a constraint to an existing table, and the credits table
 * already cascades its own side.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_package_addons', function (Blueprint $table): void {
            $table->boolean('is_trial')->default(false)->after('status');
            $table->unsignedBigInteger('trial_credit_id')->nullable()->after('payment_intent_id');
            $table->index('trial_credit_id');
        });
    }

    public function down(): void
    {
        Schema::table('user_package_addons', function (Blueprint $table): void {
            $table->dropIndex(['trial_credit_id']);
            $table->dropColumn(['is_trial', 'trial_credit_id']);
        });
    }
};
