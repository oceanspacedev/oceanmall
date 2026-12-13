<?php

declare(strict_types=1);

namespace App\Actions\Checkout;

use App\Models\CartCheckout;
use App\Models\User;
use App\Support\CartGone;
use App\Support\CartLock;
use App\Support\CustomerGone;
use Illuminate\Support\Facades\DB;
use Shopper\Cart\Models\Cart;

/**
 * Saves the address a checkout ships to (web and app): into the buyer's
 * address book and into the cart's checkout, in one transaction that holds
 * the customer, then the cart (the lock order every cart writer follows).
 * A save refused there (the cart deleted or the account gone meanwhile)
 * changes neither.
 */
final readonly class SaveCheckoutAddress
{
    public function __construct(
        private PersistUserShippingAddress $addressBook,
    ) {}

    /**
     * @param  array<string, mixed>  $address
     * @return bool Whether the receiver changed (CartCheckout::saveAddress()): the delivery picked for the previous one is void
     *
     * @throws CartGone
     * @throws CustomerGone
     */
    public function handle(?User $user, ?Cart $cart, array $address): bool
    {
        return DB::transaction(function () use ($user, $cart, $address): bool {
            if ($user instanceof User) {
                CartLock::holdCustomer($user);
            }

            if ($cart instanceof Cart) {
                CartLock::hold($cart);
            }

            if ($user instanceof User) {
                $address['saved_address_id'] = $this->addressBook->handle($user, $address)->id;
            }

            return $cart instanceof Cart && CartCheckout::saveAddress($cart, $address);
        });
    }
}
