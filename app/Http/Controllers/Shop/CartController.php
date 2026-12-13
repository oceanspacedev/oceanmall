<?php

declare(strict_types=1);

namespace App\Http\Controllers\Shop;

use App\Actions\Cart\AddToCart;
use App\Actions\Cart\ChangeCartLines;
use App\Actions\Cart\RefreshCartLines;
use App\CheckoutSession;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Payment\ConfirmFirstAttempts;
use App\Support\CartChanged;
use App\Support\CartPricing;
use App\Support\CustomerCart;
use App\Support\WebCart;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Shopper\Cart\CartSessionManager;
use Shopper\Cart\Exceptions\CartCompletedException;
use Shopper\Cart\Exceptions\InsufficientStockException;

final class CartController extends Controller
{
    public function index(): Response
    {
        $cart = resolve(CartSessionManager::class)->current();

        $notices = $cart ? resolve(RefreshCartLines::class)->handle($cart) : [];

        if ($notices !== []) {
            Inertia::flash('toast', ['type' => 'info', 'message' => implode(' ', $notices)]);
        }

        // The cart as stored now, priced in memory: the page writes no pricing row.
        $context = $cart
            ? resolve(CartPricing::class)->quote($cart)
            : null;
        $cart?->lines->loadMorph('purchasable', [
            ProductVariant::class => ['media', 'product.media'],
            Product::class => ['media'],
        ]);

        return Inertia::render('shop/cart', [
            'cart' => $cart,
            'cartContext' => $context,
            'couponCode' => $cart?->coupon_code,
        ]);
    }

    public function add(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'product_id' => ['required', 'integer', 'exists:'.shopper_table('products').',id'],
            'variant_id' => ['nullable', 'integer', 'exists:'.shopper_table('product_variants').',id'],
            'quantity' => ['nullable', 'integer', 'min:1', 'max:10'],
        ]);

        $product = Product::query()->scopes('publish')->findOrFail($data['product_id']);
        $variant = isset($data['variant_id'])
            ? ProductVariant::query()->where('product_id', $product->id)->findOrFail($data['variant_id'])
            : null;

        try {
            resolve(AddToCart::class)->handle(
                $product,
                $variant,
                (int) ($data['quantity'] ?? 1),
            );
        } catch (InsufficientStockException) {
            Inertia::flash('toast', [
                'type' => 'error',
                'message' => 'Stok tidak mencukupi.',
            ]);

            return back()->withErrors(['cart' => 'Stok tidak mencukupi.']);
        } catch (CartCompletedException) {
            return $this->cartOrdered();
        } catch (\InvalidArgumentException $e) {
            Inertia::flash('toast', [
                'type' => 'error',
                'message' => $e->getMessage(),
            ]);

            return back()->withErrors(['cart' => $e->getMessage()]);
        }

        $this->invalidateCheckoutSession();

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'Produk ditambahkan ke keranjang.',
        ]);

        return back();
    }

    public function update(Request $request, int $line): RedirectResponse
    {
        $data = $request->validate([
            'quantity' => ['required', 'integer', 'min:1', 'max:10'],
        ]);

        $cart = resolve(CartSessionManager::class)->current();

        if (! $cart) {
            return back();
        }

        // A line of another cart: the page showed a cart the session no longer reads.
        $cartLine = $cart->lines()->with('purchasable')->find($line) ?? throw new CartChanged;
        $unavailableReason = CustomerCart::unavailableReason($cartLine);
        if ($unavailableReason !== null) {
            Inertia::flash('toast', [
                'type' => 'error',
                'message' => $unavailableReason,
            ]);

            return back()->withErrors(['cart' => $unavailableReason]);
        }

        try {
            resolve(ChangeCartLines::class)->update($cart, $line, (int) $data['quantity']);
        } catch (ModelNotFoundException) {
            throw new CartChanged;
        } catch (InsufficientStockException) {
            Inertia::flash('toast', [
                'type' => 'error',
                'message' => 'Stok tidak mencukupi.',
            ]);

            return back()->withErrors(['cart' => 'Stok tidak mencukupi.']);
        } catch (CartCompletedException) {
            return $this->cartOrdered();
        }

        $this->invalidateCheckoutSession();

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'Jumlah produk diperbarui.',
        ]);

        return back();
    }

    public function destroy(int $line): RedirectResponse
    {
        $cart = resolve(CartSessionManager::class)->current();

        if (! $cart) {
            return back();
        }

        try {
            resolve(ChangeCartLines::class)->remove($cart, $line);
        } catch (ModelNotFoundException) {
            // A line of another cart: the page showed a cart the session no longer reads.
            throw new CartChanged;
        } catch (CartCompletedException) {
            return $this->cartOrdered();
        }

        $this->invalidateCheckoutSession();

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'Produk dihapus dari keranjang.',
        ]);

        return back();
    }

    public function clear(Request $request): RedirectResponse
    {
        // Only the cart the page showed (WebCart::shown()).
        $cart = resolve(WebCart::class)->shown($request);

        if ($cart) {
            try {
                resolve(ChangeCartLines::class)->clear($cart);
            } catch (CartCompletedException) {
                return $this->cartOrdered();
            }
        }

        $this->invalidateCheckoutSession();

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'Keranjang dikosongkan.',
        ]);

        return back();
    }

    /**
     * The cart changed (ChangeCartLines voided the delivery picked for its
     * old contents): so is the payment picked for them. The address stays.
     */
    private function invalidateCheckoutSession(): void
    {
        ConfirmFirstAttempts::dropForm();
        session()->forget([CheckoutSession::KEY, 'stripe_order_number']);
    }

    /**
     * Another tab or the app ordered this cart while the change waited for
     * it: nothing changed.
     */
    private function cartOrdered(): RedirectResponse
    {
        $message = __('Keranjang ini sudah menjadi pesanan. Muat ulang halaman untuk melihat keranjangmu.');
        Inertia::flash('toast', ['type' => 'error', 'message' => $message]);

        return back()->withErrors(['cart' => $message]);
    }
}
