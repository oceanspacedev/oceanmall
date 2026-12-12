<?php

declare(strict_types=1);

namespace App\Models;

use App\Actions\Checkout\AttachCartShippingAddress;
use App\DTO\AllocationPlan;
use App\DTO\CheckoutPurchase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Shopper\Cart\Models\Cart;

/**
 * Where a cart's order ships and the delivery picked for it: the address,
 * the picked rates and the allocation plan they were quoted for. A web
 * session or the app's cached state is saved whole by whichever request
 * ends last, so a page or submit that read it before another tab saved an
 * address would put the old address back. This row is written in place.
 *
 * Only an address save writes the address unconditionally. Every other
 * write applies only while the row is still at the revision its writer
 * read, and moves it on: a request that read an older checkout changes
 * nothing.
 *
 * @property int $cart_id
 * @property int $revision
 * @property array<string, mixed>|null $shipping_address
 * @property list<array<string, mixed>>|null $shipping_option
 * @property array<int, array<string, mixed>>|null $shipping_options_by_shipment
 * @property array<string, mixed>|null $allocation_plan
 */
final class CartCheckout extends Model
{
    private const array NO_DELIVERY = [
        'shipping_option' => null,
        'shipping_options_by_shipment' => null,
        'allocation_plan' => null,
    ];

    protected $guarded = [];

    /**
     * The cart's checkout as stored now; an empty one before anything is
     * saved for the cart.
     */
    public static function of(Cart $cart): self
    {
        return self::query()->firstWhere('cart_id', $cart->id) ?? new self(['cart_id' => $cart->id, 'revision' => 0]);
    }

    /**
     * The cart's checkout as stored now, held until the transaction ends.
     */
    public static function lockedFor(Cart $cart): self
    {
        return self::query()->where('cart_id', $cart->id)->lockForUpdate()->first() ?? new self(['cart_id' => $cart->id, 'revision' => 0]);
    }

    /**
     * The address the buyer saved: the cart's order ships to it, and the
     * cart's own address row (which Shopper builds the order address and the
     * tax from) says the same. Another receiver voids the delivery picked
     * for the previous one; the same receiver saved again keeps it.
     *
     * @param  array<string, mixed>  $address
     * @return bool Whether the receiver changed
     */
    public static function saveAddress(Cart $cart, array $address): bool
    {
        return DB::transaction(static function () use ($cart, $address): bool {
            $stored = self::query()->firstOrCreate(['cart_id' => $cart->id], ['revision' => 0]);
            $changed = CheckoutPurchase::address((array) $stored->shipping_address) !== CheckoutPurchase::address($address);

            if ($changed || ! $stored->writeIfUnchanged(['shipping_address' => $address], nextRevision: false)) {
                self::query()->whereKey($stored->getKey())->update(self::columns(['shipping_address' => $address, ...self::NO_DELIVERY], next: true));
            }

            resolve(AttachCartShippingAddress::class)->handle($cart, $address);

            return $changed;
        });
    }

    /**
     * Checkout applying the buyer's default address to a cart that has none:
     * only while the cart still has the checkout this instance read.
     *
     * @param  array<string, mixed>  $address
     */
    public function applyDefaultAddress(Cart $cart, array $address): bool
    {
        if (! $this->exists) {
            $created = self::query()->firstOrCreate(['cart_id' => $cart->id], ['revision' => 0]);
            $this->setRawAttributes($created->getAttributes(), true);
            $this->exists = true;
        }

        if ($this->shipping_address !== null || ! $this->writeIfUnchanged(['shipping_address' => $address, ...self::NO_DELIVERY])) {
            return false;
        }

        resolve(AttachCartShippingAddress::class)->handle($cart, $address);

        return true;
    }

    /**
     * The delivery the buyer picked from what was quoted for the address
     * this instance read; false when the checkout changed since.
     *
     * @param  list<array<string, mixed>>  $shippingOption
     * @param  array<int, array<string, mixed>>  $byShipment
     */
    public function pickDelivery(array $shippingOption, array $byShipment, ?AllocationPlan $plan): bool
    {
        return $this->exists && $this->shipping_address !== null && $this->writeIfUnchanged([
            'shipping_option' => $shippingOption,
            'shipping_options_by_shipment' => $byShipment,
            'allocation_plan' => $plan,
        ]);
    }

    /**
     * Forgets a picked delivery the couriers no longer quote, unless the
     * checkout changed since this instance read it.
     */
    public function dropDelivery(): void
    {
        $this->writeIfUnchanged(self::NO_DELIVERY);
    }

    /**
     * The cart changed (lines, coupon, owner): the delivery picked for its
     * old contents is void. The address stays.
     */
    public static function forgetDelivery(Cart $cart): void
    {
        self::query()->where('cart_id', $cart->id)->update(self::columns(self::NO_DELIVERY, next: true));
    }

    /**
     * The shopper moved to another country: the address is void too.
     */
    public static function forget(Cart $cart): void
    {
        self::query()->where('cart_id', $cart->id)->update(self::columns(['shipping_address' => null, ...self::NO_DELIVERY], next: true));
    }

    /**
     * The checkout keys orders and quotes read (shipping_address,
     * shipping_option, shipping_options_by_shipment, allocation_plan), the
     * ones set.
     *
     * @return array<string, mixed>
     */
    public function checkout(): array
    {
        return array_filter([
            'shipping_address' => $this->shipping_address,
            'shipping_option' => $this->shipping_option,
            'shipping_options_by_shipment' => $this->shipping_options_by_shipment,
            'allocation_plan' => $this->allocation_plan,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'revision' => 'integer',
            'shipping_address' => 'array',
            'shipping_option' => 'array',
            'shipping_options_by_shipment' => 'array',
            'allocation_plan' => 'array',
        ];
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function writeIfUnchanged(array $values, bool $nextRevision = true): bool
    {
        $written = self::query()
            ->whereKey($this->getKey())
            ->where('revision', $this->revision)
            ->update(self::columns($values, next: $nextRevision));

        return $written === 1;
    }

    /**
     * Column values for a query update: the JSON columns encoded, and the
     * revision moved on when $next.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private static function columns(array $values, bool $next): array
    {
        $columns = array_map(
            static fn (mixed $value): ?string => $value === null ? null : json_encode($value, JSON_THROW_ON_ERROR),
            $values,
        );

        return $next ? [...$columns, 'revision' => DB::raw('revision + 1')] : $columns;
    }
}
