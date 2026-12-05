<?php

use Database\Seeders\NotificationTemplateSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Give already-provisioned databases the current template defaults.
 *
 * `notification_templates` starts empty, and a deployment that ran
 * `php artisan migrate` without the seeders has no rows at all — which silently
 * switched push (and email) off for every event type. The seeder only inserts
 * missing rows, so it is safe to run here and brings newly added event types
 * (campaign decisions, gateway payments, admin messages) to existing installs.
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
        // The rows are shared with NotificationTemplateSeeder and may have been
        // edited in the admin console, so a rollback must not delete them.
    }
};
