<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\Orders\GenerateInvoiceNumber;
use App\Actions\Shipping\NormalizeShipmentStatus;
use App\Http\Middleware\EnsureCpanelIsStaffOnly;
use App\Models\OrderShipment;
use App\Models\User;
use App\Shipping\ShipmentMetadata;
use App\Support\OrderDocumentPdf;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Shopper\Core\Enum\OrderRefundStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderRefund;

/**
 * Renders the printable HTML/PDF-ready A4 commercial / tax invoice for an order.
 */
final class OrderInvoiceController extends Controller
{
    public function customer(Request $request, Order $order): View|Response
    {
        abort_unless((int) $order->customer_id === (int) $request->user()?->id, 403);

        return $this->renderInvoice($order, isStaff: false, download: $request->boolean('download'));
    }

    public function signedCustomer(Request $request, Order $order): View|Response
    {
        return $this->renderInvoice($order, isStaff: false, download: $request->boolean('download'));
    }

    public function staff(Request $request, Order $order): View|Response
    {
        $user = $request->user();

        // The same order permission as the order page (Order\Detail::mount).
        abort_unless(
            $user instanceof User
            && EnsureCpanelIsStaffOnly::userIsStaff($user)
            && ($user->isAdmin() || Gate::allows('read_orders')),
            403,
        );

        return $this->renderInvoice($order, isStaff: true, download: $request->boolean('download'));
    }

    private function renderInvoice(Order $order, bool $isStaff, bool $download = false): View|Response
    {
        $order->loadMissing([
            'items',
            'customer',
            'shippingAddress',
            'billingAddress',
            'shippingOption.carrier',
            'paymentMethod',
        ]);

        if ($order->payment_status === PaymentStatus::Paid && (! is_string($order->invoice_number) || trim($order->invoice_number) === '')) {
            $invoiceNumber = resolve(GenerateInvoiceNumber::class)->handle($order);
            $order->forceFill([
                'invoice_number' => $invoiceNumber,
                'paid_at' => $order->paid_at ?? now(),
            ])->save();
            $order->refresh();
        }

        $itemsSubtotal = (int) $order->items->sum(static fn ($item): int => (int) $item->unit_price_amount * (int) $item->quantity);
        $discountAmount = (int) $order->items->sum(static fn ($item): int => (int) ($item->discount_amount ?? 0));
        $orderShipments = OrderShipment::query()
            ->where('order_id', $order->id)
            ->get(['id', 'status', 'cost', 'metadata']);
        $liveShipments = $orderShipments->reject(
            static fn (OrderShipment $shipment): bool => strtolower(trim((string) $shipment->status)) === NormalizeShipmentStatus::CANCELLED
                || ShipmentMetadata::isSupersededByReship($shipment, $orderShipments),
        );
        $activeCost = (int) $liveShipments->sum(
            static fn (OrderShipment $shipment): int => ShipmentMetadata::effectiveCost($shipment, $orderShipments),
        );
        $shipmentsCost = ($liveShipments->isNotEmpty() && $activeCost > 0)
            ? $activeCost
            : ($orderShipments->isNotEmpty()
                ? (int) $orderShipments
                    ->reject(static fn (OrderShipment $shipment): bool => ShipmentMetadata::isSupersededByReship($shipment, $orderShipments))
                    ->sum('cost')
                : 0);
        $shippingAmount = (int) ($order->shippingOption?->price ?? ($shipmentsCost > 0 ? $shipmentsCost : max(0, (int) $order->price_amount - $itemsSubtotal + $discountAmount)));
        $refundedTotal = (int) OrderRefund::query()
            ->where('order_id', $order->id)
            ->where('status', '!=', OrderRefundStatus::Rejected->value)
            ->where('status', '!=', OrderRefundStatus::Cancelled->value)
            ->sum('amount');

        $isPkp = (bool) (shopper_setting('is_pkp', false) ?? false);
        $grandTotal = (int) $order->price_amount;
        $dpp = $isPkp ? (int) round($grandTotal / 1.11) : $grandTotal;
        $ppn = $isPkp ? max(0, $grandTotal - $dpp) : 0;

        $data = [
            'order' => $order,
            'isStaff' => $isStaff,
            'storeName' => (string) (shopper_setting('name', false) ?: config('app.name', 'OceanMall')),
            'legalName' => (string) (shopper_setting('pkp_name', false) ?: shopper_setting('legal_name', false) ?: shopper_setting('name', false) ?: config('app.name')),
            'storeEmail' => (string) (shopper_setting('email', false) ?: ''),
            'storePhone' => (string) (shopper_setting('phone_number', false) ?: ''),
            'storeAddress' => (string) (shopper_setting('pkp_address', false) ?: trim(implode(', ', array_filter([
                shopper_setting('street_address', false),
                shopper_setting('city', false),
                shopper_setting('state', false),
                shopper_setting('postal_code', false),
            ])))),
            'isPkp' => $isPkp,
            'companyNpwp' => (string) (shopper_setting('company_npwp', false) ?: ''),
            'itemsSubtotal' => $itemsSubtotal,
            'discountAmount' => $discountAmount,
            'shippingAmount' => $shippingAmount,
            'refundedTotal' => $refundedTotal,
            'grandTotal' => $grandTotal,
            'dpp' => $dpp,
            'ppn' => $ppn,
        ];

        if ($download) {
            $safeRef = preg_replace('/[^A-Za-z0-9._-]+/', '-', trim((string) ($order->invoice_number ?: $order->number))) ?: (string) $order->id;

            return response(OrderDocumentPdf::invoice($data), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="invoice-'.$safeRef.'.pdf"',
            ]);
        }

        return view('invoices.order', $data);
    }
}
