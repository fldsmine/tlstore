<?php

use Database\Seeders\NotificationTemplateSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Give already-provisioned databases the four free-trial notice templates.
 *
 * Without a row the notice still reaches the member's inbox, but the push copy
 * and the admin's ability to switch it off both depend on the template. The
 * seeder only inserts missing rows, so running it here adds the new event types
 * and leaves every edited template alone.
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
