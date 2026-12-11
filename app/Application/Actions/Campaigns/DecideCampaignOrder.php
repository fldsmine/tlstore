<?php

namespace App\Application\Actions\Campaigns;

use App\Application\Campaigns\CampaignOrderRefund;
use App\Application\Money\CurrencyMinorUnits;
use App\Models\Admin;
use App\Models\Ad;
use App\Models\AuditLog;
use App\Models\LedgerEntry;
use App\Models\Notification;
use App\Models\UserCampaignOrder;
use App\Models\Wallet;
use App\Models\Transaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class DecideCampaignOrder
{
    public function handle(Admin $admin, UserCampaignOrder $order, string $decision, ?string $note = null): UserCampaignOrder
    {
        return DB::transaction(function () use ($admin, $order, $decision, $note): UserCampaignOrder {
            $order = UserCampaignOrder::query()->lockForUpdate()->findOrFail($order->id);
            if ($order->status !== 'pending') {
                throw ValidationException::withMessages(['order' => 'This campaign order has already been reviewed.']);
            }

            if ($decision === 'rejected') {
                // The task budget goes back to the top-up wallet; the service
                // fee is the platform's charge for reviewing the campaign and
                // is non-refundable.
                $refund = CampaignOrderRefund::quote($order);
                $wallet = Wallet::query()->where('user_id', $order->user_id)->where('wallet_type', 'topup_fund')
                    ->where('currency', $order->debited_currency)->lockForUpdate()->firstOrFail();

                if ($refund['refund_minor'] > 0) {
                    LedgerEntry::query()->firstOrCreate(
                        ['idempotency_key' => 'campaign-order:'.$order->id.':refund'],
                        [
                            'wallet_id' => $wallet->id,
                            'entry_type' => 'campaign_order_refund',
                            'direction' => 'credit',
                            'amount_minor' => $refund['refund_minor'],
                            'status' => 'posted',
                            'source_type' => 'user_campaign_order',
                            'source_id' => $order->id,
                            'description' => 'Refund for rejected campaign '.$order->campaign_name,
                            'metadata' => [
                                'campaign_order_id' => $order->id,
                                'campaign_total_minor' => $order->total_minor,
                                'campaign_subtotal_minor' => $order->subtotal_minor,
                                'refund_minor' => $refund['refund_minor'],
                                'retained_service_fee_minor' => $refund['retained_minor'],
                                'service_fee_percent' => $refund['fee_percent'],
                                'refund_currency' => $refund['currency'],
                            ],
                            'available_at' => now(), 'posted_at' => now(),
                        ],
                    );
                }

                $order->refunded_at = $refund['refund_minor'] > 0 ? now() : null;
            } else {
                $description = ucfirst(match ($order->action) {
                    'followers', 'follower', 'subscribers' => 'Follow or subscribe to the campaign target.',
                    'likes', 'page_like' => 'Like the campaign page or target content.',
                    'post_share' => 'Share the target content publicly.',
                    'join' => 'Join the campaign target on Telegram.',
                    'channel' => 'Follow the WhatsApp channel.',
                    default => 'Complete the requested social action.',
                });
                if (filled($order->instructions)) {
                    $description .= "\n\nCampaign instructions: {$order->instructions}";
                }
                Ad::query()->firstOrCreate(
                    ['user_campaign_order_id' => $order->id],
                    [
                        'campaign_key' => 'user-campaign-'.Str::lower(Str::random(24)),
                        'title' => $order->campaign_name,
                        'type' => $order->platform,
                        'description' => $description,
                        'share_message' => $description,
                        'owner_id' => $order->user_id,
                        'destination_url' => $order->target_url,
                        // The service fee is retained by the platform; the
                        // action subtotal funds the task rewards.
                        'paid_amount' => CurrencyMinorUnits::fromMinor($order->subtotal_minor, $order->currency),
                        'currency' => $order->currency,
                        'total_share' => 0,
                        'reserved_share' => 0,
                        'share_reward' => CurrencyMinorUnits::fromMinor($order->unit_price_minor, $order->currency),
                        'maximum_share' => $order->quantity,
                        'status' => 'active',
                        'starts_at' => now(),
                        'featured' => false,
                    ],
                );
            }

            $order->status = $decision;
            $order->admin_note = $note;
            $order->reviewed_by_admin_id = $admin->id;
            $order->reviewed_at = now();
            $order->save();
            Transaction::query()->where('reference', 'campaign-order:'.$order->id)->update([
                'status' => $decision,
                'updated_at' => now(),
            ]);

            $refund = $decision === 'rejected' ? CampaignOrderRefund::quote($order) : null;

            Notification::query()->firstOrCreate(
                ['notification_key' => 'campaign-order-decision-'.$order->id],
                [
                    'user_id' => $order->user_id,
                    'type' => 'campaign_decision',
                    'title' => $decision === 'approved' ? 'Campaign approved' : 'Campaign not approved',
                    'body' => $decision === 'approved'
                        ? 'Your campaign “'.$order->campaign_name.'” was approved and is now live on '.ucfirst((string) $order->platform).'.'
                        : 'Your campaign “'.$order->campaign_name.'” was not approved. '.($note ? $note.' ' : '')
                            .'The campaign budget was returned to your top-up wallet; the service fee is non-refundable.',
                    'data' => [
                        'campaign_order_id' => $order->id,
                        'campaign_name' => $order->campaign_name,
                        'platform' => ucfirst((string) $order->platform),
                        'status' => $decision,
                        'refund_minor' => $refund['refund_minor'] ?? 0,
                        'retained_service_fee_minor' => $refund['retained_minor'] ?? 0,
                        'currency' => $refund['currency'] ?? (string) $order->debited_currency,
                    ],
                ],
            );

            AuditLog::query()->create([
                'actor_admin_id' => $admin->id,
                'action' => 'campaign_order.'.$decision,
                'entity_type' => 'user_campaign_order',
                'entity_id' => (string) $order->id,
                'before_values' => ['status' => 'pending'],
                'after_values' => array_filter([
                    'status' => $decision,
                    'note' => $note,
                    'refunded_at' => $order->refunded_at?->toISOString(),
                    'refund_minor' => $refund['refund_minor'] ?? null,
                    'retained_service_fee_minor' => $refund['retained_minor'] ?? null,
                ], static fn ($value): bool => $value !== null),
                'created_at' => now(),
            ]);

            return $order->fresh(['user:id,full_name,username,email', 'reviewedBy:id,full_name,email', 'ad:id,user_campaign_order_id,status,title']);
        });
    }
}
