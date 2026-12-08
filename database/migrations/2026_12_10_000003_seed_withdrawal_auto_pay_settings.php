<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Auto-payout settings.
 *
 * The console renders these from App\Application\Settings\SystemSettingsSchema;
 * this migration only makes sure an existing database has the rows. Every insert
 * is "insert or ignore", so an administrator's saved choice is never overwritten.
 *
 *   withdrawals.auto_provider    the provider that receives "Auto pay"
 *                                (Bachs is the only one implemented today);
 *   withdrawals.auto_pay_enabled turns the console's auto-pay actions off
 *                                without removing the provider.
 */
return new class extends Migration
{
    private const KEYS = ['withdrawals.auto_provider', 'withdrawals.auto_pay_enabled'];

    public function up(): void
    {
        if (! DB::getSchemaBuilder()->hasTable('system_settings')) {
            return;
        }

        $now = now();

        $rows = [
            ['setting_key' => 'withdrawals.auto_provider', 'value' => json_encode('bachs'), 'is_public' => false],
            ['setting_key' => 'withdrawals.auto_pay_enabled', 'value' => json_encode(true), 'is_public' => false],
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

        DB::table('system_settings')->whereIn('setting_key', self::KEYS)->delete();
    }
};
