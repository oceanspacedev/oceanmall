<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Cart\ApplyCartCoupon;
use App\Actions\Cart\ChangeCartLines;
use App\Actions\Cart\CouponOutcome;
use App\Actions\Cart\RefreshCartLines;
use App\Actions\Cart\RemoveCartCoupon;
use App\Http\Controllers\Controller;
use App\Models\DiscountRedemption;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Support\CartChanged;
use App\Support\CartGone;
use App\Support\CartPricing;
use App\Support\CustomerCart;
use App\Support\CustomerCatalogPresenter;
use App\Support\CustomerCheckoutState;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Shopper\Cart\Exceptions\CartCompletedException;
use Shopper\Cart\Exceptions\InsufficientStockException;
use Shopper\Cart\Exceptions\InvalidDiscountException;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Enum\DiscountStatus;
use Shopper\Core\Enum\ProductType;
use Shopper\Core\Models\Discount;
use Throwable;

final class CartController extends Controller
{
    public function __construct(
        private readonly CustomerCart $customerCart,
        private readonly CustomerCatalogPresenter $presenter,
        private readonly CustomerCheckoutState $checkoutState,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $user = $this->actor($request);
        $guestToken = $this->customerCart->tokenFrom($request);

        if ($user instanceof User) {
            return $this->cartResponse($this->customerCart->current($user, $guestToken));
        }

        if (is_string($guestToken)) {
            $cart = $this->customerCart->findGuest($guestToken);

            return $cart instanceof Cart
                ? $this->cartResponse($cart)
                : response()->json(['data' => $this->presenter->emptyCart()]);
        }

        return response()->json(['data' => $this->presenter->emptyCart()]);
    }

    public function add(Request $request): JsonResponse
    {
        $data = $request->validate([
            'product_id' => ['required', 'integer', 'exists:'.shopper_table('products').',id'],
            'variant_id' => ['nullable', 'integer', 'exists:'.shopper_table('product_variants').',id'],
            'quantity' => ['nullable', 'integer', 'min:1', 'max:'.CustomerCart::MAX_LINE_QUANTITY],
            // "Buy now": set the line to exactly this quantity instead of adding to it.
            'replace' => ['nullable', 'boolean'],
        ]);

        $product = Product::query()->scopes('publish')->findOrFail($data['product_id']);
        $variant = isset($data['variant_id'])
            ? ProductVariant::query()->where('product_id', $product->id)->find($data['variant_id'])
            : null;

        if (isset($data['variant_id']) && $variant === null) {
            return response()->json(['message' => 'Varian tidak ditemukan untuk produk ini.'], 422);
        }

        if ($variant === null && $product->variants()->exists()) {
            return response()->json(['message' => 'Pilih varian produk sebelum menambah ke keranjang.'], 422);
        }

        if ($product->type === ProductType::External) {
            return response()->json(['message' => 'Produk eksternal tidak dapat dibeli melalui keranjang.'], 422);
        }

        $cart = $this->writableCart($request);
        if (! $cart instanceof Cart) {
            return $this->missingCartToken();
        }

        $purchasable = $variant ?? $product;
        $price = method_exists($purchasable, 'getPrice') ? $purchasable->getPrice($cart->currency_code) : null;
        if (! $price || (int) $price->amount <= 0) {
            return response()->json(['message' => 'Harga produk belum tersedia.'], 422);
        }
        $quantity = (int) ($data['quantity'] ?? 1);

        try {
            if ($data['replace'] ?? false) {
                resolve(ChangeCartLines::class)->set($cart, $purchasable, $quantity);
            } else {
                resolve(ChangeCartLines::class)->add($cart, $purchasable, $quantity);
            }
        } catch (InsufficientStockException) {
            return response()->json(['message' => 'Stok tidak mencukupi.'], 422);
        } catch (CartCompletedException) {
            return $this->cartOrdered();
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $this->forgetPayment($request);

        return $this->cartResponse($cart->refresh());
    }

    public function update(Request $request, int $line): JsonResponse
    {
        $data = $request->validate([
            'quantity' => ['required', 'integer', 'min:1', 'max:'.CustomerCart::MAX_LINE_QUANTITY],
        ]);

        $cart = $this->existingCart($request);
        if (! $cart instanceof Cart) {
            return $this->missingCart();
        }

        $cartLine = $cart->lines()->with('purchasable')->findOrFail($line);
        $unavailableReason = CustomerCart::unavailableReason($cartLine);
        if ($unavailableReason !== null) {
            return response()->json(['message' => $unavailableReason], 422);
        }

        try {
            resolve(ChangeCartLines::class)->update($cart, $line, (int) $data['quantity']);
        } catch (InsufficientStockException) {
            return response()->json(['message' => 'Stok tidak mencukupi.'], 422);
        } catch (CartCompletedException) {
            return $this->cartOrdered();
        }

        $this->forgetPayment($request);

        return $this->cartResponse($cart->refresh());
    }

    public function destroy(Request $request, int $line): JsonResponse
    {
        $cart = $this->existingCart($request);
        if (! $cart instanceof Cart) {
            return $this->missingCart();
        }

        try {
            resolve(ChangeCartLines::class)->remove($cart, $line);
        } catch (CartCompletedException) {
            return $this->cartOrdered();
        }

        $this->forgetPayment($request);

        return $this->cartResponse($cart->refresh());
    }

    public function clear(Request $request): JsonResponse
    {
        $cart = $this->existingCart($request);

        // Only the cart the screen showed, when the app names it.
        CartChanged::unlessShownBy($request, $cart);

        if (! $cart instanceof Cart) {
            // Nothing to clear is still a successful "empty cart".
            return response()->json(['data' => $this->presenter->emptyCart()]);
        }

        try {
            resolve(ChangeCartLines::class)->clear($cart);
        } catch (CartCompletedException) {
            return $this->cartOrdered();
        }

        $this->forgetPayment($request);

        return $this->cartResponse($cart->refresh());
    }

    public function applyCoupon(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:50'],
        ]);
        $code = strtoupper(trim($data['code']));
        $cart = $this->existingCart($request);
        if (! $cart instanceof Cart) {
            return $this->missingCart();
        }

        if ($cart->lines()->count() < 1) {
            return response()->json(['message' => 'Keranjang masih kosong.'], 422);
        }

        $discount = Discount::query()->whereRaw('lower(code) = ?', [mb_strtolower($code)])->first();
        if (! $discount instanceof Discount || ! $discount->is_active || $discount->status !== DiscountStatus::Active) {
            return response()->json(['message' => 'Kode kupon tidak valid.'], 422);
        }

        if ($discount->hasReachedLimit()) {
            return response()->json(['message' => 'Kuota kupon sudah habis.'], 422);
        }

        $userEmail = $this->actor($request)?->email;
        if ($discount->usage_limit_per_user && is_string($userEmail) && DiscountRedemption::hasActiveRedemption($discount->id, $userEmail)) {
            return response()->json(['message' => 'Kupon ini hanya dapat digunakan satu kali per akun/email.'], 422);
        }

        try {
            $outcome = resolve(ApplyCartCoupon::class)->handle($cart, $discount);
        } catch (InvalidDiscountException) {
            return response()->json(['message' => 'Kode kupon tidak valid.'], 422);
        } catch (CartGone $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);

            return response()->json(['message' => 'Kupon tidak bisa dipakai.'], 422);
        }

        if ($outcome === CouponOutcome::Refused) {
            return response()->json(['message' => 'Kupon tidak dapat digunakan untuk keranjang ini.'], 422);
        }

        // ApplyCartCoupon voided the delivery with the new discount; the
        // method remembered for the old total goes with it. The same coupon
        // for the same discount keeps both.
        if ($outcome === CouponOutcome::Applied) {
            $this->forgetPayment($request);
        }

        return $this->cartResponse($cart->refresh());
    }

    public function removeCoupon(Request $request): JsonResponse
    {
        $cart = $this->existingCart($request);
        if (! $cart instanceof Cart) {
            return $this->missingCart();
        }

        resolve(RemoveCartCoupon::class)->handle($cart);
        $this->forgetPayment($request);

        return $this->cartResponse($cart->refresh());
    }

    private function cartResponse(Cart $cart): JsonResponse
    {
        $notices = resolve(RefreshCartLines::class)->handle($cart);
        // The cart as stored now, priced in memory: the answer writes no pricing row.
        $context = resolve(CartPricing::class)->quote($cart);
        $cart->lines->loadMorph('purchasable', [
            ProductVariant::class => ['media', 'product.media'],
            Product::class => ['media'],
        ]);
        $context = $cart->lines->isEmpty() ? null : $context;

        return response()->json([
            'data' => $this->presenter->cart($cart, $context, $notices),
        ]);
    }

    private function writableCart(Request $request): ?Cart
    {
        $user = $this->actor($request);
        $guestToken = $this->customerCart->tokenFrom($request);

        if ($user instanceof User) {
            return $this->customerCart->current($user, $guestToken);
        }

        if (is_string($guestToken)) {
            return $this->customerCart->forGuest($guestToken);
        }

        return null;
    }

    private function existingCart(Request $request): ?Cart
    {
        $user = $this->actor($request);
        $guestToken = $this->customerCart->tokenFrom($request);

        if ($user instanceof User) {
            return $this->customerCart->current($user, $guestToken);
        }

        return is_string($guestToken) ? $this->customerCart->findGuest($guestToken) : null;
    }

    private function actor(Request $request): ?User
    {
        $user = $request->user('sanctum') ?? $request->user();

        return $user instanceof User ? $user : null;
    }

    /**
     * The cart changed (a line change voided the delivery with it, see
     * ChangeCartLines; a coupon change, ApplyCartCoupon): the payment method
     * picked for its old total is void too.
     */
    private function forgetPayment(Request $request): void
    {
        $user = $this->actor($request);
        if ($user instanceof User) {
            $this->checkoutState->forget($user);
        }
    }

    /**
     * The website or another device ordered this cart while the change
     * waited for it: nothing changed.
     */
    private function cartOrdered(): JsonResponse
    {
        return response()->json(['message' => __('Keranjang ini sudah menjadi pesanan. Muat ulang halaman untuk melihat keranjangmu.')], 409);
    }

    private function missingCartToken(): JsonResponse
    {
        return response()->json(['message' => 'Kirim X-Cart-Token atau masuk dulu.'], 422);
    }

    private function missingCart(): JsonResponse
    {
        return response()->json(['message' => 'Keranjang tidak ditemukan.'], 422);
    }
}
