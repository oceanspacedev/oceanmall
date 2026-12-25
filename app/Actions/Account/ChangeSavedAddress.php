<?php

declare(strict_types=1);

namespace App\Actions\Account;

use App\Actions\Checkout\PersistUserShippingAddress;
use App\Models\CartCheckout;
use App\Models\User;
use App\Support\CartLock;
use App\Support\CustomerCart;
use App\Support\CustomerGone;
use Illuminate\Support\Facades\DB;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Models\Address;

/**
 * Edits or deletes an address of the customer's address book. The open cart's
 * checkout keeps its own copy of the address it ships to: an order would still
 * go to the address the buyer just corrected or deleted. The copy follows an
 * edit, and goes with a deleted address (checkout then starts from the default
 * one again). Locks in CartLock's order: the customer, then the cart.
 */
final readonly class ChangeSavedAddress
{
    public function __construct(
        private CustomerCart $carts,
        private PersistUserShippingAddress $addressBook,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws CustomerGone
     */
    public function update(User $user, Address $address, array $data): void
    {
        DB::transaction(function () use ($user, $address, $data): void {
            $cart = $this->cartShippingTo($user, $address);
            $address->update($data);

            if ($cart === null) {
                return;
            }

            $edited = $this->addressBook->toCheckoutShippingAddress($address->refresh());

            // Another country may be another zone and currency: the buyer picks again.
            if ($edited !== null && (int) $edited['country_id'] === (int) (CartCheckout::of($cart)->shipping_address['country_id'] ?? 0)) {
                CartCheckout::saveAddress($cart, $edited);
            } else {
                CartCheckout::forget($cart);
            }
        });
    }

    /**
     * @throws CustomerGone
     */
    public function delete(User $user, Address $address): void
    {
        DB::transaction(function () use ($user, $address): void {
            $cart = $this->cartShippingTo($user, $address);
            $address->delete();

            if ($cart !== null) {
                CartCheckout::forget($cart);
            }
        });
    }

    /** The customer's open cart, held, when its checkout ships to this address. */
    private function cartShippingTo(User $user, Address $address): ?Cart
    {
        CartLock::holdCustomer($user);
        $cart = $this->carts->open($user);

        if ($cart === null || ! CartLock::holdIfPresent($cart)) {
            return null;
        }

        $open = $cart->newQuery()->whereKey($cart->getKey())->whereNull('completed_at')->exists();

        return $open && (int) (CartCheckout::of($cart)->shipping_address['saved_address_id'] ?? 0) === (int) $address->id ? $cart : null;
    }
}
