<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\AddressController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CartController;
use App\Http\Controllers\Api\V1\CatalogController;
use App\Http\Controllers\Api\V1\CheckoutController;
use App\Http\Controllers\Api\V1\DestinationController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\OrderController;
use App\Http\Controllers\Api\V1\ProfileController;
use App\Http\Controllers\Api\V1\ReviewReportController;
use App\Http\Controllers\Api\V1\TwoFactorController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::post('auth/register', [AuthController::class, 'register'])->middleware('throttle:mobile-register');
    Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:mobile-login');
    Route::post('auth/forgot-password', [ProfileController::class, 'forgotPassword'])->middleware('throttle:mobile-password-reset');
    Route::post('auth/reset-password', [ProfileController::class, 'resetPassword'])->middleware('throttle:mobile-password-reset');

    Route::get('catalog/home', [CatalogController::class, 'home']);
    Route::get('catalog/featured', [CatalogController::class, 'featured']);
    Route::get('catalog/promo', [CatalogController::class, 'promo']);
    Route::get('catalog/brands', [CatalogController::class, 'brands']);
    Route::get('catalog/collections', [CatalogController::class, 'collections']);
    Route::get('catalog/products', [CatalogController::class, 'products']);
    Route::get('catalog/products/{slug}', [CatalogController::class, 'product']);
    Route::get('catalog/search', [CatalogController::class, 'search'])->middleware('throttle:mobile-search');
    Route::get('catalog/categories', [CatalogController::class, 'categories']);
    Route::get('catalog/categories/{slug}', [CatalogController::class, 'category']);
    Route::get('catalog/collections/{slug}', [CatalogController::class, 'collection']);

    Route::middleware('auth.optional')->group(function (): void {
        Route::get('cart', [CartController::class, 'show']);
        Route::post('cart/items', [CartController::class, 'add'])->middleware('throttle:mobile-cart');
        Route::post('cart/buy-now', [CartController::class, 'buyNow'])->middleware('throttle:mobile-cart');
        Route::patch('cart/items/{line}', [CartController::class, 'update'])->middleware('throttle:mobile-cart')->where('line', '[0-9]{1,18}');
        Route::delete('cart/items/{line}', [CartController::class, 'destroy'])->middleware('throttle:mobile-cart')->where('line', '[0-9]{1,18}');
        Route::delete('cart', [CartController::class, 'clear'])->middleware('throttle:mobile-cart');
        Route::post('cart/coupon', [CartController::class, 'applyCoupon'])->middleware('throttle:coupon');
        Route::delete('cart/coupon', [CartController::class, 'removeCoupon'])->middleware('throttle:mobile-cart');
    });

    Route::middleware('auth:sanctum')->group(function (): void {
        Route::post('auth/logout', [AuthController::class, 'logout']);
        Route::get('auth/me', [AuthController::class, 'me']);
        Route::post('auth/email/verification-notification', [AuthController::class, 'resendVerificationEmail'])
            ->middleware('throttle:mobile-verify-resend');
        Route::delete('auth/me', [AuthController::class, 'destroy'])->middleware('throttle:mobile-account-delete');
        Route::patch('auth/profile', [ProfileController::class, 'update'])->middleware('throttle:account-profile');
        Route::put('auth/password', [ProfileController::class, 'updatePassword'])->middleware('throttle:mobile-password-change');
        Route::get('auth/two-factor', [TwoFactorController::class, 'show']);
        Route::post('auth/two-factor/enable', [TwoFactorController::class, 'enable'])->middleware('throttle:mobile-two-factor');
        Route::post('auth/two-factor/confirm', [TwoFactorController::class, 'confirm'])->middleware('throttle:mobile-two-factor');
        Route::post('auth/two-factor/recovery-codes', [TwoFactorController::class, 'recoveryCodes'])->middleware('throttle:mobile-two-factor');
        Route::post('auth/two-factor/recovery-codes/regenerate', [TwoFactorController::class, 'regenerateRecoveryCodes'])->middleware('throttle:mobile-two-factor');
        Route::delete('auth/two-factor', [TwoFactorController::class, 'disable'])->middleware('throttle:mobile-two-factor');

        Route::get('checkout', [CheckoutController::class, 'show']);
        Route::get('checkout/destinations', DestinationController::class)->middleware('throttle:checkout-destinations');

        Route::get('orders', [OrderController::class, 'index']);
        Route::get('orders/{number}', [OrderController::class, 'show']);
        Route::get('orders/{number}/payment-proofs/{proof}', [OrderController::class, 'showProof'])->where('proof', '[0-9]{1,18}');

        // Email verification never gates buying or paying: it only proves the address.
        Route::post('checkout/shipping-address', [CheckoutController::class, 'saveShippingAddress'])->middleware('throttle:checkout-quote');
        Route::post('checkout/shipping-address/saved', [CheckoutController::class, 'applySavedAddress'])->middleware('throttle:checkout-quote');
        Route::post('checkout/shipping-option', [CheckoutController::class, 'saveShippingOption'])->middleware('throttle:checkout-quote');
        Route::post('checkout/place-order', [CheckoutController::class, 'placeOrder'])->middleware('throttle:mobile-place-order');

        Route::post('orders/{number}/retry-payment', [OrderController::class, 'retryPayment'])->middleware('throttle:checkout-payment');
        Route::post('orders/{number}/sync-payment', [OrderController::class, 'syncPayment'])->middleware('throttle:mobile-sync-payment');
        Route::post('orders/{number}/shipments/{shipment}/track', [OrderController::class, 'track'])
            ->where('shipment', '[0-9]{1,18}')
            ->middleware('throttle:shipment-track');
        Route::post('orders/{number}/confirm-received', [OrderController::class, 'confirmReceived'])->middleware('throttle:order-action');
        Route::post('orders/{number}/cancel', [OrderController::class, 'cancel'])->middleware('throttle:order-action');
        Route::post('orders/{number}/returns', [OrderController::class, 'storeReturn'])->middleware('throttle:order-action');
        Route::post('orders/{number}/payment-proof', [OrderController::class, 'uploadProof'])->middleware('throttle:order-action');

        Route::post('catalog/products/{slug}/reviews', [CatalogController::class, 'storeReview'])
            ->middleware('throttle:mobile-review');
        Route::post('catalog/reviews/{review}/report', ReviewReportController::class)
            ->middleware('throttle:mobile-review-report')
            ->where('review', '[0-9]{1,18}');

        Route::get('addresses', [AddressController::class, 'index']);
        Route::post('addresses', [AddressController::class, 'store'])->middleware('throttle:account-address');
        Route::patch('addresses/{address}', [AddressController::class, 'update'])->where('address', '[0-9]{1,18}')->middleware('throttle:account-address');
        Route::delete('addresses/{address}', [AddressController::class, 'destroy'])->where('address', '[0-9]{1,18}')->middleware('throttle:account-address');
        Route::patch('addresses/{address}/default-shipping', [AddressController::class, 'setDefaultShipping'])->where('address', '[0-9]{1,18}')->middleware('throttle:account-address');
        Route::patch('addresses/{address}/default-billing', [AddressController::class, 'setDefaultBilling'])->where('address', '[0-9]{1,18}')->middleware('throttle:account-address');

        Route::get('notifications', [NotificationController::class, 'index']);
        Route::post('notifications/read-all', [NotificationController::class, 'markAllRead'])->middleware('throttle:account-notification');
        Route::post('notifications/{notification}/read', [NotificationController::class, 'markRead'])
            ->whereUuid('notification')
            ->middleware('throttle:account-notification');
    });
});
