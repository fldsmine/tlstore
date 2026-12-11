<?php

use Database\Seeders\NotificationTemplateSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Replace the original plain-text notification bodies with the designed ones.
 *
 * Every event template used to hold a short "Hello {{fullname}} … Thanks,
 * {{site_name}}" paragraph. The seeder now ships a designed HTML body (heading,
 * status pill, detail card, next steps and a promotional call to action) plus a
 * richer plain-text push copy, but `insertOrIgnore` only fills in missing rows,
 * so a database that was provisioned before this change would keep the old copy.
 *
 * The refresh is deliberately guarded: only rows whose `email_body` still
 * contains no markup — that is, rows nobody has rewritten yet — are updated. An
 * administrator's own HTML body (including the welcome and referral emails) and
 * the `email_status` / `firebase_status` / `sms_status` switches are never
 * touched, so switching a channel off or rewriting a message in the console
 * survives a deploy.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('notification_templates')) {
            return;
        }

        $now = now();

        foreach ((new NotificationTemplateSeeder())->shipped() as $act => $row) {
            DB::table('notification_templates')
                ->where('act', $act)
                // The shipped bodies were plain text; anything with a tag in it
                // came from the console and stays as the administrator wrote it.
                ->where('email_body', 'not like', '%<%')
                ->update([
                    'subject' => $row['subject'],
                    'email_body' => $row['email_body'],
                    'firebase_body' => $row['firebase_body'],
                    'shortcodes' => $row['shortcodes'],
                    'updated_at' => $now,
                ]);
        }
    }

    public function down(): void
    {
        // Templates are editable in the console; a rollback must not overwrite
        // whatever the administrator has since written.
    }
};
