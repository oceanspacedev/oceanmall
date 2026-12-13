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
use App\Support\CartOwner;
use App\Support\CartPricing;
use App\Support\CustomerCart;
use App\Support\WebCart;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Shopper\Cart\Exceptions\CartCompletedException;
use Shopper\Cart\Exceptions\InsufficientStockException;
use Shopper\Cart\Models\Cart;

final class CartController extends Controller
{
    public function index(): Response
    {
        // Cleaned, priced and loaded while the session's cart is held and
        // checked as the session's (CartOwner::read()): the page shows what
        // that cart held then.
        [$cart, $context, $notices] = CartOwner::web()->read(static function (?Cart $cart): array {
            if (! $cart instanceof Cart) {
                return [null, null, []];
            }

            $notices = resolve(RefreshCartLines::class)->handle($cart);
            // The cart as stored now, priced in memory: the page writes no pricing row.
            $context = resolve(CartPricing::class)->quote($cart);
            $cart->lines->loadMorph('purchasable', [
                ProductVariant::class => ['media', 'product.media'],
                Product::class => ['media'],
            ]);

            return [$cart, $context, $notices];
        });

        if ($notices !== []) {
            Inertia::flash('toast', ['type' => 'info', 'message' => implode(' ', $notices)]);
        }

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

        try {
            // The refusal to show; false when the session holds no cart.
            $refused = CartOwner::web()->write(static function (?Cart $cart) use ($line, $data): string|false|null {
                if (! $cart instanceof Cart) {
                    return false;
                }

                // A line of another cart: the page showed a cart the session no longer reads.
                $cartLine = $cart->lines()->with('purchasable')->find($line) ?? throw new CartChanged;
                $unavailableReason = CustomerCart::unavailableReason($cartLine);

                if ($unavailableReason !== null) {
                    return $unavailableReason;
                }

                resolve(ChangeCartLines::class)->update($cart, $line, (int) $data['quantity']);

                return null;
            });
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

        if ($refused === false) {
            return back();
        }

        if (is_string($refused)) {
            Inertia::flash('toast', [
                'type' => 'error',
                'message' => $refused,
            ]);

            return back()->withErrors(['cart' => $refused]);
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
        try {
            $removed = CartOwner::web()->write(static function (?Cart $cart) use ($line): bool {
                if (! $cart instanceof Cart) {
                    return false;
                }

                resolve(ChangeCartLines::class)->remove($cart, $line);

                return true;
            });
        } catch (ModelNotFoundException) {
            // A line of another cart: the page showed a cart the session no longer reads.
            throw new CartChanged;
        } catch (CartCompletedException) {
            return $this->cartOrdered();
        }

        if (! $removed) {
            return back();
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
        // Only the cart the page showed, checked once held (WebCart::confirmShown()).
        try {
            CartOwner::web()->write(static function (?Cart $cart) use ($request): void {
                WebCart::confirmShown($request, $cart);

                if ($cart instanceof Cart) {
                    resolve(ChangeCartLines::class)->clear($cart);
                }
            });
        } catch (CartCompletedException) {
            return $this->cartOrdered();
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
