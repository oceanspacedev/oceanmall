<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\Orders\GenerateInvoiceNumber;
use App\Http\Middleware\EnsureCpanelIsStaffOnly;
use App\Models\OrderShipment;
use App\Models\User;
use App\Support\OrderDocumentPdf;
use App\Support\OrderRefunds;
use App\Support\OrderTotals;
use App\Support\StoreSettings;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Order;

/**
 * Renders the printable HTML/PDF-ready A4 commercial / tax invoice for an order.
 */
final class OrderInvoiceController extends Controller
{
    public function customer(Request $request, Order $order): View|Response
    {
        abort_unless((int) $order->customer_id === (int) $request->user()?->id, 404);

        return $this->renderInvoice($order, isStaff: false, download: $request->boolean('download'));
    }

    /**
     * {order} is the order's code, or its id in a link signed before the code.
     * Looked up only once `signed` accepted the link, so an unsigned request
     * learns nothing about which orders exist.
     */
    public function signedCustomerById(Request $request, string $order): View|Response
    {
        $id = filter_var($order, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $found = $id === false
            ? Order::query()->where('public_id', $order)->first()
            : Order::query()->whereKey($id)->first();

        abort_unless($found instanceof Order, 404);

        return $this->renderInvoice($found, isStaff: false, download: $request->boolean('download'));
    }

    /**
     * Legacy signed invoice URLs issued by order number before the
     * 2026_12_17_000100 unique-number migration. Rejects any number shared by
     * two orders (checked current-before-renumbered_from so an in-flight
     * migration cannot slip through) to prevent cross-customer invoice leaks.
     */
    public function signedCustomer(Request $request, string $number): View|Response
    {
        $order = Order::query()->where('number', $number)->first();

        if (! $order instanceof Order || (string) $order->number !== $number) {
            abort(404);
        }

        $hasRenumberedColumn = Schema::hasColumn(shopper_table('orders'), 'renumbered_from');

        if (Order::withTrashed()->where('id', '!=', $order->id)->where('number', $number)->exists()
            || ($hasRenumberedColumn && Order::withTrashed()->where('renumbered_from', $number)->exists())) {
            abort(403);
        }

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
            DB::transaction(static function () use ($order): void {
                $locked = Order::query()->whereKey($order->id)->lockForUpdate()->first();
                if (! $locked instanceof Order) {
                    return;
                }
                if ($locked->payment_status !== PaymentStatus::Paid || (is_string($locked->invoice_number) && trim($locked->invoice_number) !== '')) {
                    return;
                }

                $invoiceNumber = resolve(GenerateInvoiceNumber::class)->handle($locked);
                $locked->forceFill([
                    'invoice_number' => $invoiceNumber,
                    'paid_at' => $locked->paid_at ?? now(),
                ])->save();
            }, 5);
            $order->refresh();
        }

        // The same lines the buyer reads on the order page, in the app and in the mails.
        $totals = OrderTotals::of($order, OrderShipment::query()->where('order_id', $order->id)->get(['id', 'status', 'cost', 'metadata']));
        $refundedTotal = OrderRefunds::shownTo($order);

        $settings = resolve(StoreSettings::class)->many([
            'is_pkp',
            'name',
            'pkp_name',
            'legal_name',
            'email',
            'phone_number',
            'pkp_address',
            'street_address',
            'city',
            'state',
            'postal_code',
            'company_npwp',
        ], ttl: 300);

        $isPkp = (bool) ($settings['is_pkp'] ?? false);
        $grandTotal = (int) $order->price_amount;
        $dpp = $isPkp ? (int) round($grandTotal / 1.11) : $grandTotal;
        $ppn = $isPkp ? max(0, $grandTotal - $dpp) : 0;

        $data = [
            'order' => $order,
            'isStaff' => $isStaff,
            'storeName' => (string) (($settings['name'] ?? null) ?: config('app.name', 'OceanMall')),
            'legalName' => (string) (($settings['pkp_name'] ?? null) ?: ($settings['legal_name'] ?? null) ?: ($settings['name'] ?? null) ?: config('app.name')),
            'storeEmail' => (string) (($settings['email'] ?? null) ?: ''),
            'storePhone' => (string) (($settings['phone_number'] ?? null) ?: ''),
            'storeAddress' => (string) (($settings['pkp_address'] ?? null) ?: trim(implode(', ', array_filter([
                $settings['street_address'] ?? null,
                $settings['city'] ?? null,
                $settings['state'] ?? null,
                $settings['postal_code'] ?? null,
            ])))),
            'isPkp' => $isPkp,
            'companyNpwp' => (string) (($settings['company_npwp'] ?? null) ?: ''),
            'itemsSubtotal' => $totals['subtotal'],
            'discountAmount' => $totals['discount'],
            'shippingAmount' => $totals['shipping'],
            // PPN checkout added on top of the prices: a row of its own, or the lines do not add up
            // to the total. A PKP invoice reads its PPN out of the total (DPP / PPN rows).
            'taxOnTop' => ! $isPkp && ! $totals['tax_inclusive'] ? $totals['tax'] : 0,
            'refundedTotal' => $refundedTotal,
            // What the buyer paid for the order once money went back; null for an order that never
            // took its payment (a voided order's refund came out of a payment that landed late).
            'netPaid' => OrderRefunds::tookPayment($order) ? max(0, $grandTotal - $refundedTotal) : null,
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
