<?php

declare(strict_types=1);

namespace App\Http\Controllers\Billing;

use App\Billing\BalanceService;
use App\Billing\BillingUnavailable;
use App\Billing\PaymentMismatch;
use App\Billing\YooKassaGateway;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

final class YooKassaWebhookController extends Controller
{
    public function __invoke(Request $request, BalanceService $service): Response
    {
        if (!YooKassaGateway::available()) return response('', 503);
        if (!$request->isJson() || strlen($request->getContent()) > 65536) return response('', 400);
        try { $body = json_decode($request->getContent(), true, 32, JSON_THROW_ON_ERROR); }
        catch (\JsonException) { return response('', 400); }
        if (!is_array($body) || ($body['type'] ?? null) !== 'notification' || !is_array($body['object'] ?? null)) return response('', 400);
        $event = $body['event'] ?? null; $object = $body['object'];
        if (!in_array($event, ['payment.succeeded','payment.canceled','refund.succeeded'], true)) return response('', 200);
        if (!YooKassaGateway::uuid($object['id'] ?? null)) return response('', 400);
        try {
            if ($event === 'refund.succeeded') {
                if (!YooKassaGateway::uuid($object['payment_id'] ?? null)) return response('', 400);
                $service->refundNotification($object['id'], $object['payment_id']);
            } else {
                $service->paymentNotification($object['id'], $object['metadata']['nh_balance_topup'] ?? null);
            }
        } catch (PaymentMismatch) {
            Log::warning('Rejected unverified billing notification', ['event' => $event]);
            return response('', 422);
        } catch (BillingUnavailable) {
            return response('', 503); // Ask provider to retry. Do not mark the event processed.
        }
        return response('', 200)->header('Cache-Control', 'no-store');
    }
}
