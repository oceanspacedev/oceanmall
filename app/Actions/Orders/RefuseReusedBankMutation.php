<?php

declare(strict_types=1);

namespace App\Actions\Orders;

use RuntimeException;
use Shopper\Core\Models\Order;
use Shopper\Payment\Enum\TransactionStatus;
use Shopper\Payment\Enum\TransactionType;
use Shopper\Payment\Models\PaymentTransaction;

/**
 * One bank mutation pays one order: staff confirming a transfer (proof
 * approval, the order page's manual mark-paid) cannot settle a second order
 * with a reference that already settled another. COD remittance is not
 * checked here, one courier remittance settles many orders.
 */
final class RefuseReusedBankMutation
{
    public function handle(Order $order, string $reference): void
    {
        $settledOrderId = PaymentTransaction::query()
            ->where('driver', 'manual')
            ->where('type', TransactionType::Capture)
            ->where('status', TransactionStatus::Success)
            ->where('order_id', '!=', $order->id)
            ->whereRaw('lower(reference) = ?', [mb_strtolower(trim($reference))])
            ->value('order_id');

        if ($settledOrderId !== null) {
            throw new RuntimeException(sprintf(
                'Referensi mutasi %s sudah melunasi pesanan #%s. Satu mutasi bank hanya untuk satu pesanan.',
                trim($reference),
                Order::query()->whereKey($settledOrderId)->value('number'),
            ));
        }
    }
}
