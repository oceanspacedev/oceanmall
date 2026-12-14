<?php

declare(strict_types=1);

namespace App\Integrations\Komerce\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Integrations\Komerce\Actions\Payment\MarkOrderPaidFromKomerce;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Shopper\Payment\Exceptions\PaymentException;
use Shopper\Payment\Facades\Payment;

final class KomercePaymentWebhookController extends Controller
{
    public function __invoke(Request $request, MarkOrderPaidFromKomerce $markOrderPaid): JsonResponse
    {
        try {
            $result = Payment::driver('komerce')->handleWebhook(
                payload: ['_raw_body' => $request->getContent()],
                headers: [
                    'x-callback-api-key' => (string) $request->header('X-Callback-Api-Key', ''),
                ],
            );
        } catch (PaymentException) {
            return response()->json(['status' => 'invalid_secret'], 401);
        }

        // Only the signed raw body identifies the payment. Laravel request
        // input also includes unsigned query parameters.
        $paymentId = $result->reference;
        if ($result->action !== 'captured' || $paymentId === null) {
            return response()->json(['status' => 'handled']);
        }

        // This signed callback says PAID: the status is read back fresh, not
        // from the short status cache (a "pending" answer cached a moment
        // before the customer paid must not decide it).
        Cache::forget('komerce:payment-status:'.hash('sha256', $paymentId));

        // Only Payment API charges call back here: an order that moved to
        // QRISLY on a retry is still read back at the Payment API.
        $verdict = $markOrderPaid->handle($paymentId, 'payment_api', verifyEvenIfUnentitled: true);

        // Signal a temporary failure. Komerce does not guarantee redelivery.
        if (in_array($verdict, ['lookup_failed', 'not_paid'], true)) {
            return response()->json(['status' => $verdict], 503)->header('Retry-After', '30');
        }

        return response()->json(['status' => 'handled']);
    }
}
