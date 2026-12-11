<?php

use Database\Seeders\NotificationTemplateSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Give already-provisioned databases the welcome and referral signup templates.
 *
 * Registration now writes a `welcome` notification and, when a referral code was
 * used, a `referral_signup` notification for the referrer. Without a template row
 * the inbox copy still appears but both emails are skipped — notification email
 * needs an `act` with `email_status` on. The seeder only inserts missing rows, so
 * running it here adds the two new event types and leaves every edited template
 * (and every other event type) exactly as the admin left it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('notification_templates')) {
            return;
        }

        (new NotificationTemplateSeeder())->run();
    }

    public function down(): void
    {
        // Shared with NotificationTemplateSeeder and editable in the console:
        // a rollback must not delete rows an admin may have changed.
    }
};
