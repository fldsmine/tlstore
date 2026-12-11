<?php

namespace App\Console\Commands;

use App\Models\Notification;
use App\Models\UserPackageAddon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The two moments a free trial needs the member's attention after it starts.
 *
 *   grant  — sent by GrantPackageAddonTrialCredit, when the plan activates
 *   ending — this command, `--notice-days` (2) before the trial ends
 *   ended  — this command, when it lapses; the member is asked to buy or renew
 *
 * Every notice is created once per entitlement (the notification key carries the
 * id), so running the command hourly never repeats itself. A trial that lapses
 * is also closed here: its row moves from `active` to `expired`, which the app
 * and the admin list both read.
 */
class NotifyPackageAddonTrials extends Command
{
    protected $signature = 'app:notify-package-addon-trials
        {--notice-days=2 : Days before the end of a trial to warn the member}
        {--limit=500 : Maximum entitlements to process per pass}';

    protected $description = 'Warn members before a free proxy trial ends, close lapsed trials and ask them to buy or renew';

    public function handle(): int
    {
        $noticeDays = min(max((int) $this->option('notice-days'), 1), 30);
        $limit = min(max((int) $this->option('limit'), 1), 5000);
        $now = now();

        $report = ['checked' => 0, 'warned' => 0, 'ended' => 0, 'failed' => 0];

        // 1. Lapsed trials: close the entitlement, then ask for a renewal.
        $lapsed = UserPackageAddon::query()
            ->with(['addon:id,name'])
            ->where('is_trial', true)
            ->where('status', 'active')
            ->whereNotNull('ends_at')
            ->where('ends_at', '<=', $now)
            ->orderBy('ends_at')
            ->limit($limit)
            ->get();

        foreach ($lapsed as $entitlement) {
            $report['checked']++;

            try {
                $name = (string) ($entitlement->addon?->name ?: 'proxy');
                $endsAt = $entitlement->ends_at;

                $entitlement->update(['status' => 'expired']);

                $created = $this->notify(
                    $entitlement,
                    'package-addon-trial-ended-',
                    'package_addon_trial_ended',
                    'Free trial ended: '.$name,
                    'Your free '.$name.' trial ended on '.($endsAt?->toDateString() ?? 'schedule')
                    .'. Buy or renew the proxy to keep submitting app reviews without a break.',
                );

                if ($created) {
                    $report['ended']++;
                }
            } catch (Throwable $exception) {
                $report['failed']++;
                $this->warn('Could not close free trial '.$entitlement->id.': '.$exception->getMessage());
            }
        }

        // 2. Trials ending inside the notice window: one warning each.
        $ending = UserPackageAddon::query()
            ->with(['addon:id,name'])
            ->where('is_trial', true)
            ->where('status', 'active')
            ->whereNotNull('ends_at')
            ->where('ends_at', '>', $now)
            ->where('ends_at', '<=', $now->copy()->addDays($noticeDays))
            ->orderBy('ends_at')
            ->limit($limit)
            ->get();

        foreach ($ending as $entitlement) {
            $report['checked']++;

            try {
                $name = (string) ($entitlement->addon?->name ?: 'proxy');
                $endsAt = $entitlement->ends_at;
                $daysLeft = max(1, (int) round($now->copy()->startOfDay()->diffInDays($endsAt?->copy()->startOfDay() ?? $now)));

                $created = $this->notify(
                    $entitlement,
                    'package-addon-trial-ending-',
                    'package_addon_trial_ending',
                    $daysLeft === 1 ? 'Your free trial ends tomorrow' : 'Your free trial ends in '.$daysLeft.' days',
                    'Your free '.$name.' trial ends on '.($endsAt?->toDateString() ?? 'schedule')
                    .'. Buy or renew the proxy before then to keep submitting app reviews.',
                );

                if ($created) {
                    $report['warned']++;
                }
            } catch (Throwable $exception) {
                $report['failed']++;
                $this->warn('Could not warn about free trial '.$entitlement->id.': '.$exception->getMessage());
            }
        }

        $report['notice_days'] = $noticeDays;

        Log::info('package-addon-trial-report', $report);

        $this->table(
            ['Metric', 'Count'],
            [
                ['Checked', $report['checked']],
                ['Ended', $report['ended']],
                ['Warned', $report['warned']],
                ['Failed', $report['failed']],
            ],
        );

        $this->info(
            "Closed {$report['ended']} lapsed free trial(s); warned {$report['warned']} ending in {$noticeDays} day(s)."
        );

        return $report['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** One notification per entitlement per moment, whatever the schedule does. */
    private function notify(
        UserPackageAddon $entitlement,
        string $keyPrefix,
        string $type,
        string $title,
        string $body,
    ): bool {
        $notification = Notification::query()->firstOrCreate(
            ['notification_key' => $keyPrefix.$entitlement->id],
            [
                'user_id' => $entitlement->user_id,
                'type' => $type,
                'title' => $title,
                'body' => $body,
                'data' => [
                    'package_addon_id' => $entitlement->package_addon_id,
                    'package_addon_name' => (string) ($entitlement->addon?->name ?: 'proxy'),
                    'entitlement_id' => $entitlement->id,
                    'trial_credit_id' => $entitlement->trial_credit_id,
                    'is_trial' => true,
                    'ends_at' => $entitlement->ends_at?->toIso8601String(),
                    'ends_on' => $entitlement->ends_at?->toFormattedDateString(),
                ],
            ],
        );

        return $notification->wasRecentlyCreated;
    }
}
