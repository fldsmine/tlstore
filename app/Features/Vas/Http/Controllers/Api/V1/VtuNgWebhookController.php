<?php

namespace App\Features\Vas\Http\Controllers\Api\V1;

use App\Application\Actions\Vas\ReconcileVasOrder;
use App\Models\VtuOrder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Receives VTU.ng `transaction.*` events.
 *
 * Unlike VTpass' shared-secret header, VTU.ng signs the raw body:
 * `X-VTU-Signature-256: sha256=<hmac-sha256(raw body, webhook secret)>`. The
 * event payload is only a hint — the order is re-queried through VTU.ng (by the
 * Idempotency-Key stored on the order) before any wallet or status change.
 */
final class VtuNgWebhookController
{
    public function __invoke(Request $request, ReconcileVasOrder $reconcile): JsonResponse
    {
        $secret = (string) config('services.vtu_ng.webhook_secret');
        if ($secret === '') {
            return response()->json(['message' => 'VTU.ng webhook is not configured.'], 503);
        }

        $provided = (string) $request->header('X-VTU-Signature-256', '');
        $expected = 'sha256='.hash_hmac('sha256', $request->getContent(), $secret);
        if ($provided === '' || ! hash_equals($expected, $provided)) {
            return response()->json(['message' => 'Webhook signature check failed.'], 401);
        }

        $idempotencyKey = trim((string) data_get($request->json()->all(), 'data.idempotency_key', ''));
        $reference = trim((string) data_get($request->json()->all(), 'data.reference', ''));

        $order = $this->findOrder($idempotencyKey, $reference);
        if (! $order) {
            // Acknowledge unknown events quickly so VTU.ng stops retrying them.
            return response()->json(['received' => true, 'status' => 'unknown_order']);
        }

        try {
            $order = $reconcile->handle($order);

            return response()->json(['received' => true, 'status' => $order->status->value]);
        } catch (Throwable $exception) {
            Log::error('VTU.ng webhook reconciliation failed', [
                'idempotency_key' => $idempotencyKey !== '' ? $idempotencyKey : null,
                'order_id' => $order->id,
                'exception' => $exception::class,
            ]);

            return response()->json(['message' => 'Order reconciliation failed.'], 500);
        }
    }

    private function findOrder(string $idempotencyKey, string $reference): ?VtuOrder
    {
        if ($idempotencyKey !== '') {
            $order = VtuOrder::query()
                ->where('provider', 'vtu_ng')
                ->where('meta->provider_request_key', $idempotencyKey)
                ->first();
            if ($order) {
                return $order;
            }
        }

        return $reference !== ''
            ? VtuOrder::query()->where('request_id', $reference)->first()
            : null;
    }
}
