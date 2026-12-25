<?php

declare(strict_types=1);

use App\Http\Controllers\Account\AddressController;
use App\Http\Controllers\Account\ConfirmOrderReceivedController;
use App\Http\Controllers\Account\NotificationController;
use App\Http\Controllers\Account\OrderActionController;
use App\Http\Controllers\Account\OrderController as AccountOrderController;
use App\Http\Controllers\Account\RetryOrderPaymentController;
use App\Http\Controllers\Account\SyncOrderPaymentController;
use App\Http\Controllers\Account\TrackShipmentController;
use App\Http\Controllers\Auth\VerifyEmailLinkController;
use App\Http\Controllers\Cpanel\FinanceExportController;
use App\Http\Controllers\Cpanel\OrderFileController;
use App\Http\Controllers\Cpanel\OverrideAllocationController;
use App\Http\Controllers\Cpanel\PrintShipmentLabelController;
use App\Http\Controllers\Cpanel\StaffTwoFactorChallengeController;
use App\Http\Controllers\Cpanel\WarehouseDocsController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\LegalPageController;
use App\Http\Controllers\OrderInvoiceController;
use App\Http\Controllers\Shop\CartController;
use App\Http\Controllers\Shop\CartCouponController;
use App\Http\Controllers\Shop\CategoryController;
use App\Http\Controllers\Shop\CheckoutController;
use App\Http\Controllers\Shop\CheckoutSuccessController;
use App\Http\Controllers\Shop\CollectionController;
use App\Http\Controllers\Shop\DestinationSearchController;
use App\Http\Controllers\Shop\HomeController;
use App\Http\Controllers\Shop\ProductController;
use App\Http\Controllers\Shop\ProductReviewController;
use App\Http\Controllers\Shop\SearchController;
use App\Http\Controllers\Shop\ZoneController;
use App\Http\Controllers\SitemapController;
use App\Http\Controllers\StripeWebhookController;
use App\Http\Responses\CustomerRecordMissing;
use App\Support\LegalContent;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// A customer's order link carries the order's code ({order:public_id}); a
// numeric one, from before the code, redirects its owner to the code.
$orderRef = '[0-9]+|[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';
// A record's id: 18 digits stay within bigint and PHP's int.
$recordId = '[0-9]{1,18}';
// Someone else's record and a missing one get the same 404.
$customerRecordMissing = static fn (Request $request, ModelNotFoundException $e): RedirectResponse => CustomerRecordMissing::answer($request, $e);

// Storefront
Route::get('/', HomeController::class)->name('home');
Route::get('sitemap.xml', SitemapController::class)
    ->withoutMiddleware('web')
    ->name('sitemap');

// Public pages the store listings link to (privacy policy, terms, support, account deletion).
Route::get('legal/{slug}', [LegalPageController::class, 'show'])
    ->whereIn('slug', LegalContent::SLUGS)
    ->name('legal.show');
Route::get('bantuan', [LegalPageController::class, 'support'])->name('legal.support');
Route::get('hapus-akun', [LegalPageController::class, 'accountDeletion'])->name('legal.account-deletion');

// PWA assets & fallback routes (stateless: never start sessions or run Inertia/cart middleware)
Route::withoutMiddleware('web')->group(function (): void {
    Route::get('manifest.json', function () {
        $path = public_path('build/manifest.webmanifest');
        abort_unless(is_file($path), 404);

        return response()->file($path, [
            'Content-Type' => 'application/manifest+json',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    });
    Route::get('manifest.webmanifest', function () {
        $path = public_path('build/manifest.webmanifest');
        abort_unless(is_file($path), 404);

        return response()->file($path, [
            'Content-Type' => 'application/manifest+json',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    });
    Route::get('sw.js', function () {
        $path = public_path('build/sw.js');
        abort_unless(is_file($path), 404);

        return response()->file($path, [
            'Content-Type' => 'application/javascript',
            'Service-Worker-Allowed' => '/',
            'Cache-Control' => 'no-cache',
        ]);
    });
});
Route::get('shop', [ProductController::class, 'index'])->name('shop.index');
Route::get('shop/{product:slug}', [ProductController::class, 'show'])->name('shop.product');
Route::post('shop/{product:slug}/reviews', [ProductReviewController::class, 'store'])
    ->middleware(['auth', 'throttle:web-review'])
    ->name('shop.product.reviews.store');
Route::post('shop/reviews/{review}/report', [ProductReviewController::class, 'report'])
    ->middleware(['auth', 'throttle:web-review-report'])
    ->where('review', '[0-9]{1,18}')
    ->name('shop.reviews.report');
Route::get('email/verify/{id}/{hash}', VerifyEmailLinkController::class)
    ->middleware(['signed', 'throttle:web-verify-email'])
    ->where('id', '[0-9]{1,18}')
    ->name('verification.verify');
// {order} is the order's code; links signed before the code carry its id.
Route::get('orders/id/{order}/invoice/signed', [OrderInvoiceController::class, 'signedCustomerById'])
    ->where('order', $orderRef)
    ->middleware(['signed', 'throttle:web-signed-invoice'])
    ->name('orders.invoice.signed');
Route::get('orders/{number}/invoice/signed', [OrderInvoiceController::class, 'signedCustomer'])
    ->middleware(['signed', 'throttle:web-signed-invoice'])
    ->name('orders.invoice.signed.legacy');
Route::get('categories', [CategoryController::class, 'index'])->name('shop.categories');
Route::get('categories/{category:slug}', [CategoryController::class, 'show'])->name('shop.category');
Route::get('collections/{collection:slug}', [CollectionController::class, 'show'])->name('shop.collection');
Route::get('search', SearchController::class)->middleware('throttle:web-search')->name('shop.search');

// Cart
Route::get('cart', [CartController::class, 'index'])->name('shop.cart');
Route::middleware('throttle:web-cart')->group(function (): void {
    Route::post('cart', [CartController::class, 'add'])->name('shop.cart.add');
    Route::post('cart/coupon', [CartCouponController::class, 'store'])->middleware('throttle:coupon')->name('shop.cart.coupon.store');
    Route::delete('cart/coupon', [CartCouponController::class, 'destroy'])->name('shop.cart.coupon.destroy');
    Route::patch('cart/{line}', [CartController::class, 'update'])->where('line', '[0-9]{1,18}')->name('shop.cart.update');
    Route::delete('cart/{line}', [CartController::class, 'destroy'])->where('line', '[0-9]{1,18}')->name('shop.cart.destroy');
    Route::delete('cart', [CartController::class, 'clear'])->name('shop.cart.clear');
});

// Zone
Route::patch('zone', [ZoneController::class, 'update'])->middleware('throttle:web-zone')->name('shop.zone.update');

// Checkout (a session lost while a provider answered is not stored again:
// KeepEndedSessionEnded, on every web route)
Route::middleware(['auth'])->group(function () use ($orderRef, $customerRecordMissing): void {
    Route::get('checkout', [CheckoutController::class, 'index'])->name('shop.checkout.index');
    Route::get('checkout/destinations', DestinationSearchController::class)
        ->middleware('throttle:checkout-destinations')
        ->name('shop.checkout.destinations');
    Route::post('checkout/shipping-address', [CheckoutController::class, 'saveShippingAddress'])->middleware('throttle:checkout-quote')->name('shop.checkout.shipping-address');
    Route::post('checkout/shipping-option', [CheckoutController::class, 'saveShippingOption'])->middleware('throttle:checkout-quote')->name('shop.checkout.shipping-option');
    Route::post('checkout/prepare-payment', [CheckoutController::class, 'preparePayment'])->middleware('throttle:checkout-payment')->name('shop.checkout.prepare-payment');
    Route::post('checkout/place-order', [CheckoutController::class, 'placeOrder'])->middleware('throttle:checkout-payment')->name('shop.checkout.place-order');
    // Return URL of confirm-first payment drivers (ConfirmsBeforeOrder).
    Route::get('checkout/confirm/{driver}/return', [CheckoutController::class, 'confirmReturn'])
        ->where('driver', '[a-z0-9_-]+')
        ->name('shop.checkout.confirm-return');
    // Return URL of releases before ConfirmsBeforeOrder (in-flight Stripe payments).
    Route::get('checkout/stripe-return', [CheckoutController::class, 'stripeReturn'])->name('shop.checkout.stripe-return');
    // Links to the removed Stripe payment page; redirects to the order's payment status.
    Route::get('checkout/payment/{number}', [CheckoutController::class, 'legacyPaymentPage'])->name('shop.checkout.stripe');
    Route::get('checkout/success/{order:public_id}', CheckoutSuccessController::class)
        ->where('order', $orderRef)
        ->missing($customerRecordMissing)
        ->name('shop.checkout.success');
});

// Stateless and without a lookup: real and invented numbers get the same page.
Route::get('payment/return/mobile/{order}', static function (string $order) {
    $deepLink = 'oceanmall://order/'.rawurlencode($order);

    return response(
        '<!doctype html><html><head><meta charset="utf-8"><title>Kembali ke OceanMall</title>'
        .'<meta http-equiv="refresh" content="0;url='.e($deepLink).'"></head>'
        .'<body style="font-family:system-ui,sans-serif;padding:24px;text-align:center;">'
        .'<p>Mengalihkan kembali ke aplikasi OceanMall...</p>'
        .'<p><a href="'.e($deepLink).'">Buka Pesanan '.e($order).'</a></p>'
        .'</body></html>',
        200,
        ['Content-Type' => 'text/html; charset=UTF-8'],
    );
})->where('order', '[A-Za-z0-9._-]{1,32}')->withoutMiddleware('web')->name('payment.return.mobile');

// Webhooks (stateless: never allocate sessions)
Route::post('webhooks/stripe', StripeWebhookController::class)
    ->withoutMiddleware('web')
    ->middleware('throttle:webhook-stripe')
    ->name('webhooks.stripe');

// Provider webhooks (e.g. webhooks/komerce/*) are registered by each
// provider's own service provider, see app/Integrations/*.

// Account
// Someone else's order, proof, return, parcel or address answers like a missing one.
Route::middleware(['auth'])->prefix('account')->name('account.')->missing($customerRecordMissing)->group(function () use ($orderRef, $recordId): void {
    Route::get('orders', [AccountOrderController::class, 'index'])->name('orders');
    Route::get('orders/{order:public_id}', [AccountOrderController::class, 'show'])->where('order', $orderRef)->name('orders.show');
    Route::get('orders/{order:public_id}/invoice', [OrderInvoiceController::class, 'customer'])->where('order', $orderRef)->name('orders.invoice');
    Route::post('orders/{order:public_id}/retry-payment', RetryOrderPaymentController::class)
        ->where('order', $orderRef)
        ->middleware('throttle:checkout-payment')
        ->name('orders.retry-payment');
    Route::post('orders/{order:public_id}/sync-payment', SyncOrderPaymentController::class)
        ->where('order', $orderRef)
        ->middleware('throttle:web-sync-payment')
        ->name('orders.sync-payment');
    Route::post('orders/{order:public_id}/shipments/{shipment}/track', TrackShipmentController::class)
        ->where('order', $orderRef)
        ->where('shipment', $recordId)
        ->middleware('throttle:shipment-track')
        ->name('orders.shipments.track');
    Route::post('orders/{order:public_id}/confirm-received', ConfirmOrderReceivedController::class)
        ->where('order', $orderRef)
        ->middleware('throttle:order-action')
        ->name('orders.confirm-received');
    Route::post('orders/{order:public_id}/cancel', [OrderActionController::class, 'cancel'])
        ->where('order', $orderRef)
        ->middleware('throttle:order-action')
        ->name('orders.cancel');
    Route::post('orders/{order:public_id}/returns', [OrderActionController::class, 'storeReturn'])
        ->where('order', $orderRef)
        ->middleware('throttle:order-action')
        ->name('orders.returns.store');
    Route::post('orders/{order:public_id}/payment-proof', [OrderActionController::class, 'uploadProof'])
        ->where('order', $orderRef)
        ->middleware('throttle:order-action')
        ->name('orders.payment-proof.store');
    Route::get('orders/{order:public_id}/payment-proofs/{proof}', [OrderActionController::class, 'showProof'])
        ->where('order', $orderRef)
        ->where('proof', $recordId)
        ->name('orders.payment-proofs.show');
    Route::get('orders/{order:public_id}/returns/{returnRequest}/evidence/{index}', [OrderActionController::class, 'showReturnEvidence'])
        ->where('order', $orderRef)
        ->where(['returnRequest' => $recordId, 'index' => $recordId])
        ->name('orders.returns.evidence');

    Route::get('notifications', [NotificationController::class, 'index'])->name('notifications');
    Route::post('notifications/{notification}/read', [NotificationController::class, 'markRead'])
        ->whereUuid('notification')
        ->middleware('throttle:account-notification')
        ->name('notifications.read');
    Route::post('notifications/read-all', [NotificationController::class, 'markAllRead'])
        ->middleware('throttle:account-notification')
        ->name('notifications.read-all');

    Route::get('addresses', [AddressController::class, 'index'])->name('addresses');
    Route::post('addresses', [AddressController::class, 'store'])->middleware('throttle:account-address')->name('addresses.store');
    Route::patch('addresses/{address}', [AddressController::class, 'update'])->where('address', $recordId)->middleware('throttle:account-address')->name('addresses.update');
    Route::delete('addresses/{address}', [AddressController::class, 'destroy'])->where('address', $recordId)->middleware('throttle:account-address')->name('addresses.destroy');
    Route::patch('addresses/{address}/default-shipping', [AddressController::class, 'setDefaultShipping'])->where('address', $recordId)->middleware('throttle:account-address')->name('addresses.default-shipping');
    Route::patch('addresses/{address}/default-billing', [AddressController::class, 'setDefaultBilling'])->where('address', $recordId)->middleware('throttle:account-address')->name('addresses.default-billing');
});

// Second factor for a /cpanel staff session (EnsureStaffHasTwoFactor sends staff here).
Route::middleware('auth')
    ->prefix(config('shopper.admin.prefix', 'cpanel'))
    ->group(function (): void {
        Route::get('two-factor-challenge', [StaffTwoFactorChallengeController::class, 'show'])
            ->name('cpanel.two-factor.show');
        Route::post('two-factor-challenge', [StaffTwoFactorChallengeController::class, 'store'])
            ->middleware('throttle:cpanel-two-factor')
            ->name('cpanel.two-factor.store');
    });

// Warehouse fulfillment under Shopper /cpanel only — staff ops, not customer-facing.
Route::middleware(['auth', 'verified'])
    ->prefix(config('shopper.admin.prefix', 'cpanel'))
    ->group(function (): void {
        Route::get('orders/{order}/fulfillment/label', PrintShipmentLabelController::class)
            ->where('order', '[0-9]{1,18}')
            ->name('shopper.orders.fulfillment.print-label');
        Route::post('orders/{order}/fulfillment/override-allocation', OverrideAllocationController::class)
            ->where('order', '[0-9]{1,18}')
            ->name('shopper.orders.fulfillment.override-allocation');
        Route::get('orders/{order}/packing-slip', [WarehouseDocsController::class, 'packingSlip'])
            ->where('order', '[0-9]{1,18}')
            ->name('shopper.orders.warehouse.packing-slip');
        Route::get('orders/warehouse/pick-list', [WarehouseDocsController::class, 'pickList'])
            ->name('shopper.orders.warehouse.pick-list');
        Route::get('orders/warehouse/bulk-labels', [WarehouseDocsController::class, 'bulkLabels'])
            ->name('shopper.orders.warehouse.bulk-labels');
        Route::get('orders/{order}/invoice', [OrderInvoiceController::class, 'staff'])
            ->where('order', '[0-9]{1,18}')
            ->name('cpanel.orders.invoice');
        Route::get('reports/finance/export', FinanceExportController::class)
            ->name('cpanel.reports.finance.export');
        Route::get('orders/{order}/payment-proofs/{proof}', [OrderFileController::class, 'showProof'])
            ->where(['order' => '[0-9]{1,18}', 'proof' => '[0-9]{1,18}'])
            ->name('shopper.orders.payment-proofs.show');
        Route::get('orders/{order}/returns/{returnRequest}/evidence/{index}', [OrderFileController::class, 'showReturnEvidence'])
            ->where(['order' => '[0-9]{1,18}', 'returnRequest' => '[0-9]{1,18}', 'index' => '[0-9]{1,18}'])
            ->name('shopper.orders.returns.evidence');
    });

Route::middleware(['auth'])->group(function (): void {
    Route::get('dashboard', DashboardController::class)->name('dashboard');
});

require __DIR__.'/settings.php';
