<?php

declare(strict_types=1);

namespace App\Application\Actions\Moderation;

use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\WithdrawalRequest;
use Illuminate\Support\Facades\DB;

/**
 * Move payout requests from `pending` to `processing`.
 *
 * `processing` means "finance is paying this" — the money has not moved and the
 * ledger is untouched, so the reservation stays `reserved` and the request can
 * still be rejected (releasing the funds) or marked paid. It exists so a payout
 * run can be claimed by one administrator before anyone sends money by hand.
 *
 * Ids that are not pending are skipped with a reason instead of aborting the
 * whole run: a queue view can be a second out of date.
 */
final class MarkWithdrawalsProcessing
{
    /**
     * @param  list<int>  $ids
     * @return array{updated: list<int>, skipped: list<array{id: int, reason: string}>}
     */
    public function handle(Admin $admin, array $ids): array
    {
        $updated = [];
        $skipped = [];

        foreach (array_values(array_unique(array_map('intval', $ids))) as $id) {
            $reason = DB::transaction(function () use ($admin, $id, &$updated): ?string {
                $withdrawal = WithdrawalRequest::query()->lockForUpdate()->find($id);

                if ($withdrawal === null) {
                    return 'This request no longer exists.';
                }

                $status = $withdrawal->status instanceof \BackedEnum
                    ? (string) $withdrawal->status->value
                    : (string) $withdrawal->status;

                if ($status !== 'pending') {
                    return 'Only an awaiting request can be marked as processing.';
                }

                $withdrawal->forceFill([
                    'status' => 'processing',
                    'processed_by_admin_id' => $admin->id,
                ])->save();

                AuditLog::query()->create([
                    'actor_admin_id' => $admin->id,
                    'action' => 'withdrawal.processing',
                    'entity_type' => 'withdrawal_request',
                    'entity_id' => (string) $withdrawal->id,
                    'after_values' => ['status' => 'processing'],
                    'created_at' => now(),
                ]);

                $updated[] = $id;

                return null;
            });

            if ($reason !== null) {
                $skipped[] = ['id' => $id, 'reason' => $reason];
            }
        }

        return ['updated' => $updated, 'skipped' => $skipped];
    }
}
