<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Cart\ApplyCartCoupon;
use App\Actions\Cart\BuyNow;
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
use App\Support\NoPriceInCartCurrency;
use App\Support\ShownCart;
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

    /**
     * The cart the app shows. `read_only=1` (the read after a refused Buy
     * Now) answers with the cart a cart-wide write acts on as stored
     * (ShownCart::find()): the guest cart is not merged, no cart is created,
     * and no line, price or coupon is cleaned, so the refusal still changed
     * nothing after it. Otherwise the guest cart is merged into the
     * account's, and the lines are cleaned (RefreshCartLines).
     */
    public function show(Request $request): JsonResponse
    {
        $user = $this->actor($request);
        $guestToken = $this->customerCart->tokenFrom($request);

        if ($request->boolean('read_only')) {
            $cart = ShownCart::find($this->customerCart, $user, $guestToken);

            return $cart instanceof Cart
                ? $this->cartResponse($cart, clean: false)
                : response()->json(['data' => $this->presenter->emptyCart()]);
        }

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
            ...self::productRules(),
            // "Buy now" of app builds released before POST /cart/buy-now: set
            // the line to exactly this quantity instead of adding to it.
            'replace' => ['nullable', 'boolean'],
        ]);

        $purchasable = $this->purchasable($data);
        if ($purchasable instanceof JsonResponse) {
            return $purchasable;
        }

        $cart = $this->writableCart($request);
        if (! $cart instanceof Cart) {
            return $this->missingCartToken();
        }

        if (! self::pricedIn($purchasable, $cart)) {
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

    /**
     * "Beli sekarang": the cart the screen showed (`cart_id`, null when it
     * showed none; `cart_revision`, what it held) holds only this product
     * at this quantity, or nothing changes (BuyNow, one locked transaction
     * that also absorbs the device's guest cart). The product, its price in
     * the cart's currency and its stock are checked before any line goes: a
     * refused buy keeps the cart, and leaves no new one. Another cart than
     * the one shown, a cart with lines when the screen showed none, or a
     * cart that changed since the revision shown, is refused (409).
     */
    public function buyNow(Request $request): JsonResponse
    {
        $data = $request->validate([
            ...self::productRules(),
            'cart_id' => ['present', 'nullable', 'integer'],
            'cart_revision' => ['nullable', 'string', 'max:64'],
        ]);

        $purchasable = $this->purchasable($data);
        if ($purchasable instanceof JsonResponse) {
            return $purchasable;
        }

        $user = $this->actor($request);
        $guestToken = $this->customerCart->tokenFrom($request);
        $shown = ShownCart::from($request, $user, $guestToken);

        if (! $shown instanceof ShownCart || (! $user instanceof User && ! is_string($guestToken))) {
            return $this->missingCartToken();
        }

        try {
            $cart = resolve(BuyNow::class)->handle($user, $guestToken, $shown, $purchasable, (int) ($data['quantity'] ?? 1));
        } catch (NoPriceInCartCurrency) {
            return response()->json(['message' => 'Harga produk belum tersedia.'], 422);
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
        // Only the cart the screen showed, when the app names it: found
        // without merging the guest cart, and checked again once held.
        $shown = $this->shownCart($request);
        $cart = $shown instanceof ShownCart ? $shown->target($this->customerCart) : $this->existingCart($request);

        if (! $cart instanceof Cart) {
            // Nothing to clear is still a successful "empty cart".
            return response()->json(['data' => $this->presenter->emptyCart()]);
        }

        try {
            resolve(ChangeCartLines::class)->clear($cart, $shown?->heldCheck());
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
        // The cart the screen showed, when the app names it (ShownCart).
        $shown = $this->shownCart($request);
        $cart = $shown instanceof ShownCart ? $shown->target($this->customerCart) : $this->existingCart($request);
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
            $outcome = resolve(ApplyCartCoupon::class)->handle($cart, $discount, $shown?->heldCheck());
        } catch (InvalidDiscountException) {
            return response()->json(['message' => 'Kode kupon tidak valid.'], 422);
        } catch (CartGone|CartChanged $e) {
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
        $shown = $this->shownCart($request);
        $cart = $shown instanceof ShownCart ? $shown->target($this->customerCart) : $this->existingCart($request);
        if (! $cart instanceof Cart) {
            return $this->missingCart();
        }

        resolve(RemoveCartCoupon::class)->handle($cart, $shown?->heldCheck());
        $this->forgetPayment($request);

        return $this->cartResponse($cart->refresh());
    }

    /**
     * @param  bool  $clean  Whether the read takes off what an order would refuse (RefreshCartLines); false writes nothing
     */
    private function cartResponse(Cart $cart, bool $clean = true): JsonResponse
    {
        $notices = $clean ? resolve(RefreshCartLines::class)->handle($cart) : [];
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

    /**
     * The cart the screen showed, when the request names it (`cart_id`);
     * null from app builds released before it.
     */
    private function shownCart(Request $request): ?ShownCart
    {
        return ShownCart::from($request, $this->actor($request), $this->customerCart->tokenFrom($request));
    }

    /**
     * @return array<string, list<string>>
     */
    private static function productRules(): array
    {
        return [
            'product_id' => ['required', 'integer', 'exists:'.shopper_table('products').',id'],
            'variant_id' => ['nullable', 'integer', 'exists:'.shopper_table('product_variants').',id'],
            'quantity' => ['nullable', 'integer', 'min:1', 'max:'.CustomerCart::MAX_LINE_QUANTITY],
        ];
    }

    /**
     * The published product (or its variant) a cart line can be made of, or
     * the refusal.
     *
     * @param  array<string, mixed>  $data
     */
    private function purchasable(array $data): Product|ProductVariant|JsonResponse
    {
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

        return $variant ?? $product;
    }

    private static function pricedIn(Product|ProductVariant $purchasable, Cart $cart): bool
    {
        $price = $purchasable->getPrice($cart->currency_code);

        return $price !== null && (int) $price->amount > 0;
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
