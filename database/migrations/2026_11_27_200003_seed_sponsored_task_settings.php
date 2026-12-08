<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Sponsored-task settings.
 *
 * The console renders these from App\Application\Settings\SystemSettingsSchema;
 * this migration only makes sure an existing database has the rows (a fresh
 * install gets them from SystemSettingSeeder). Every insert is "insert or
 * ignore", so an admin's edited value is never overwritten.
 *
 *   sponsored_tasks.enabled                     the feature switch (on for now)
 *   app.auto_approve_sponsor_task.delay_minutes how long a proof waits before
 *                                               the auto-approver decides;
 *                                               0 turns the command into a
 *                                               no-op
 *   app.auto_approve_sponsor_task.spent_time    the least time (seconds) a
 *                                               member must have spent on the
 *                                               task page for a proof to be
 *                                               approved
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! DB::getSchemaBuilder()->hasTable('system_settings')) {
            return;
        }

        $now = now();

        $rows = [
            ['setting_key' => 'sponsored_tasks.enabled', 'value' => json_encode(true), 'is_public' => true],
            ['setting_key' => 'app.auto_approve_sponsor_task.delay_minutes', 'value' => json_encode(30), 'is_public' => false],
            ['setting_key' => 'app.auto_approve_sponsor_task.spent_time', 'value' => json_encode(60), 'is_public' => false],
        ];

        foreach ($rows as $row) {
            DB::table('system_settings')->insertOrIgnore([
                ...$row,
                'updated_by_admin_id' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        if (! DB::getSchemaBuilder()->hasTable('system_settings')) {
            return;
        }

        DB::table('system_settings')->whereIn('setting_key', [
            'sponsored_tasks.enabled',
            'app.auto_approve_sponsor_task.delay_minutes',
            'app.auto_approve_sponsor_task.spent_time',
        ])->delete();
    }
};
