<?php

declare(strict_types=1);

namespace App\Support;

use App\Actions\GetCountriesByZone;
use App\CheckoutSession;
use App\Models\CartCheckout;
use App\Models\Channel;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Payment\ConfirmFirstAttempts;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Shopper\Cart\CartManager;
use Shopper\Cart\CartSessionManager;
use Shopper\Cart\Exceptions\InsufficientStockException;
use Shopper\Cart\Models\Cart;
use Shopper\Cart\Models\CartLine;
use Shopper\Core\Contracts\Priceable;
use Shopper\Core\Enum\ProductType;
use Shopper\Core\Models\Discount;
use Throwable;

/**
 * Resolve the open Shopper cart for a mobile customer without PHP session.
 *
 * Guests are keyed by X-Cart-Token (stored in cart metadata), matching the
 * web storefront's session cart. Login absorbs the guest cart into the user.
 */
final class CustomerCart
{
    /** Upper bound for one cart line, shared by add, update and guest-cart merge. */
    public const MAX_LINE_QUANTITY = 10;

    public static function unavailableReason(CartLine $line): ?string
    {
        $purchasable = $line->purchasable;

        if (! $purchasable instanceof Model) {
            return 'Produk dalam keranjang sudah tidak tersedia.';
        }

        if (method_exists($purchasable, 'trashed') && $purchasable->trashed()) {
            return 'Produk dalam keranjang sudah tidak tersedia.';
        }

        $product = $purchasable instanceof ProductVariant
            ? $purchasable->product
            : $purchasable;

        if (! $product instanceof Product) {
            return 'Produk dalam keranjang sudah tidak tersedia.';
        }

        if (method_exists($product, 'trashed') && $product->trashed()) {
            return 'Produk dalam keranjang sudah tidak tersedia.';
        }

        if ($product->type === ProductType::External) {
            return 'Produk eksternal tidak dapat dibeli melalui keranjang.';
        }

        if (! $product->isPublished()) {
            return 'Produk dalam keranjang sudah tidak dipublikasikan.';
        }

        return null;
    }

    public function current(User $user, ?string $guestToken = null): Cart
    {
        $existing = $this->findCustomer($user);
        $guest = is_string($guestToken) && $guestToken !== ''
            ? $this->findGuest($guestToken)
            : null;

        if ($guest instanceof Cart && $existing instanceof Cart && $guest->id !== $existing->id) {
            $this->absorb($guest, $existing);
            // The cart's contents changed: the courier quote, allocation and
            // payment picked for the old contents are stale (the checkout
            // outlives a logout).
            $this->forgetCheckout($user, $existing);

            return $existing->refresh();
        }

        if ($guest instanceof Cart && ! $existing instanceof Cart) {
            $guest->update([
                'customer_id' => $user->id,
                'metadata' => $this->withoutGuestToken($guest->metadata),
            ]);
            // A payment still picked was picked for another cart.
            $this->forgetCheckout($user, $guest);

            return $guest->refresh();
        }

        if ($existing instanceof Cart) {
            return $existing;
        }

        return $this->createCart($user->id);
    }

    /**
     * Merge a web storefront session guest cart into the newly logged-in user's
     * open cart. Without a guest cart the session takes the user's open cart.
     */
    public function mergeSessionCart(User $user, ?Cart $sessionCart): void
    {
        if (! $sessionCart instanceof Cart || $sessionCart->completed_at !== null) {
            $this->useExistingCustomerCart($user);

            return;
        }

        if ($sessionCart->customer_id !== null && (int) $sessionCart->customer_id !== (int) $user->id) {
            resolve(CartSessionManager::class)->forget();
            $this->useExistingCustomerCart($user);

            return;
        }

        $sessionCart->loadMissing('lines.purchasable');
        $existing = $this->findCustomer($user);

        if ($sessionCart->lines->isEmpty()) {
            if ($existing instanceof Cart && (int) $existing->id !== (int) $sessionCart->id) {
                $sessionCart->addresses()->delete();
                $sessionCart->delete();
                resolve(CartSessionManager::class)->use($existing);
            }

            return;
        }

        if ($existing instanceof Cart && (int) $existing->id !== (int) $sessionCart->id) {
            $this->absorb($sessionCart, $existing);
            resolve(CartSessionManager::class)->use($existing->refresh());
            $this->forgetCheckout($user, $existing);

            return;
        }

        if ($sessionCart->customer_id === null) {
            $sessionCart->forceFill([
                'customer_id' => $user->id,
                'metadata' => $this->withoutGuestToken($sessionCart->metadata),
            ])->save();
            $this->forgetCheckout($user, $sessionCart);
        }
    }

    /**
     * The cart changed hands or contents: the delivery and payment picked
     * for it are void (AGENTS: absorbing / adopting a guest cart).
     */
    private function forgetCheckout(User $user, Cart $cart): void
    {
        CartCheckout::forgetDelivery($cart);
        resolve(CustomerCheckoutState::class)->forget($user);

        if (request()->hasSession()) {
            session()->forget(CheckoutSession::PAYMENT);
        }
    }

    public function forGuest(string $guestToken): Cart
    {
        return $this->findGuest($guestToken) ?? $this->createCart(null, $guestToken);
    }

    public function findGuest(string $guestToken): ?Cart
    {
        $cart = Cart::query()
            ->whereNull('customer_id')
            ->whereNull('completed_at')
            ->where('metadata->guest_token', $guestToken)
            ->latest('id')
            ->first();

        return $cart instanceof Cart ? $cart : null;
    }

    public function tokenFrom(Request $request): ?string
    {
        $token = $request->header('X-Cart-Token');
        if (! is_string($token)) {
            return null;
        }

        $token = trim($token);

        return Str::isUuid($token) ? $token : null;
    }

    private function useExistingCustomerCart(User $user): void
    {
        // The checkout in this session was made for the cart it held before.
        ConfirmFirstAttempts::dropForm();
        session()->forget([CheckoutSession::KEY, 'checkout_cart_id']);

        $existing = $this->findCustomer($user);

        if ($existing instanceof Cart) {
            resolve(CartSessionManager::class)->use($existing);
        }
    }

    private function findCustomer(User $user): ?Cart
    {
        // Prefer the newest open cart that still has lines: a stray empty cart
        // (e.g. created by a session-only code path) must not hide the real one.
        $cart = Cart::query()
            ->where('customer_id', $user->id)
            ->whereNull('completed_at')
            ->orderByRaw(sprintf(
                'exists (select 1 from %1$s where %1$s.cart_id = %2$s.id) desc',
                shopper_table('cart_lines'),
                shopper_table('carts'),
            ))
            ->latest('id')
            ->first();

        return $cart instanceof Cart ? $cart : null;
    }

    private function createCart(?int $customerId, ?string $guestToken = null): Cart
    {
        $countries = resolve(GetCountriesByZone::class)->handle();
        $zone = $countries->firstWhere('countryCode', 'ID') ?? $countries->first();
        $defaultChannel = Channel::query()->scopes('default')->first();

        return Cart::query()->create([
            'currency_code' => shopper_currency(),
            'channel_id' => $defaultChannel?->id,
            'zone_id' => $zone?->zoneId,
            'customer_id' => $customerId,
            'metadata' => $guestToken ? ['guest_token' => $guestToken] : null,
        ]);
    }

    private function absorb(Cart $source, Cart $target): void
    {
        $source->load('lines.purchasable');
        $manager = resolve(CartManager::class);

        foreach ($source->lines as $line) {
            $purchasable = $line->purchasable;
            if (! $purchasable instanceof Model || ! $purchasable instanceof Priceable) {
                continue;
            }

            $this->absorbLine($manager, $target, $purchasable, (int) $line->quantity);
        }

        $target->refresh();
        if (is_string($source->coupon_code) && $source->coupon_code !== '' && blank($target->coupon_code)) {
            $canonicalCode = Discount::query()
                ->whereRaw('lower(code) = ?', [mb_strtolower(trim($source->coupon_code))])
                ->value('code') ?? trim($source->coupon_code);

            try {
                $manager->applyCoupon($target, (string) $canonicalCode);
            } catch (Throwable) {
                // Keep the user cart even if the guest coupon cannot apply.
            }
        }

        $source->lines()->delete();
        $source->addresses()->delete();
        $source->delete();
    }

    /**
     * Move one guest line into the user cart, clamped to the per-line limit and
     * to available stock, so a merge never silently drops the whole line.
     */
    private function absorbLine(CartManager $manager, Cart $target, Model&Priceable $purchasable, int $quantity): void
    {
        $existing = (int) $target->lines()
            ->where('purchasable_type', $purchasable->getMorphClass())
            ->where('purchasable_id', $purchasable->getKey())
            ->value('quantity');

        $quantity = min($quantity, self::MAX_LINE_QUANTITY - $existing);
        if ($quantity < 1) {
            return;
        }

        try {
            $manager->add($target, $purchasable, $quantity);
        } catch (InsufficientStockException $e) {
            $room = $e->available - $existing;
            if ($room < 1) {
                return;
            }

            try {
                $manager->add($target, $purchasable, min($quantity, $room));
            } catch (Throwable $retry) {
                report($retry);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * @param  array<string, mixed>|null  $metadata
     * @return array<string, mixed>|null
     */
    private function withoutGuestToken(mixed $metadata): ?array
    {
        $data = is_array($metadata) ? $metadata : [];
        unset($data['guest_token']);

        return $data === [] ? null : $data;
    }
}
