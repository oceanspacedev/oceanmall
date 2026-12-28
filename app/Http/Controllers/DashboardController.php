<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Payment\PaymentActions;
use App\Shipping\ParcelHandover;
use App\Support\OrderPaymentType;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Shopper\Core\Models\Order;

final class DashboardController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $user = $request->user();

        $orders = Order::query()
            ->where('customer_id', $user->id)
            ->with('paymentMethod')
            ->latest('id')
            ->limit(5)
            ->get(['id', 'public_id', 'number', 'price_amount', 'currency_code', 'status', 'payment_status', 'shipping_status', 'payment_method_id', 'metadata', 'cancelled_at', 'created_at']);

        $awaitingPickup = ParcelHandover::awaitingPickupAmong($orders);
        $drivers = resolve(PaymentActions::class)->driverCodesForOrders($orders);

        $recentOrders = $orders
            ->map(static function (Order $order) use ($awaitingPickup, $drivers): array {
                $status = $order->status;
                $payment = $order->payment_status;

                $statusValue = $status instanceof \BackedEnum
                    ? $status->value
                    : (string) $status;
                $paymentValue = $payment instanceof \BackedEnum
                    ? $payment->value
                    : (string) $payment;

                return [
                    'id' => $order->id,
                    'public_id' => $order->public_id,
                    'number' => $order->number,
                    'price_amount' => (int) $order->price_amount,
                    'currency_code' => (string) $order->currency_code,
                    'status' => $statusValue,
                    'payment_status' => $paymentValue,
                    'shipping_status' => $order->shipping_status->value,
                    'awaiting_pickup' => $awaitingPickup[(int) $order->id],
                    // As in the order tabs: cash on delivery is never "Belum bayar".
                    'is_cod' => OrderPaymentType::isCod($order, $drivers[(int) $order->id]),
                    'cancelled_at' => $order->cancelled_at?->toIso8601String(),
                    'created_at' => optional($order->created_at)?->toIso8601String(),
                ];
            })
            ->values()
            ->all();

        return Inertia::render('dashboard', [
            'recentOrders' => $recentOrders,
            'unreadNotifications' => $user->unreadNotifications()->count(),
        ]);
    }
}
