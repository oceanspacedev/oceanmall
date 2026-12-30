<?php

declare(strict_types=1);

namespace App\DTO;

use App\Shipping\AddressDestination;
use App\Shipping\ShippingCapabilities;
use App\Stock\BundleContents;
use App\Stock\StockRecipe;
use App\Stock\StockRecipes;
use Illuminate\Support\Arr;
use Shopper\Cart\Models\Cart;
use Shopper\Cart\Models\CartLine;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderItem;

/**
 * What a checkout buys: the cart (by id), its lines (quantities and unit
 * prices), its coupon and currency, the shipping address and the picked
 * rates, and the total they come to. Two purchases are the same when their
 * hashes are.
 * The payment method is not part of it: a card attempt brings its own.
 *
 * Lines are "purchasable type:id:quantity:unit price", sorted. A bundle's
 * line adds what one bundle holds, "|type:id*units,..." (components sorted):
 * a bundle relinked after a card payment was prepared is another purchase.
 * Any other line reads as it always did, so a purchase frozen before still
 * matches.
 */
final readonly class CheckoutPurchase
{
    /**
     * @param  array<string, mixed>  $checkout  The checkout state an order is written from
     * @param  list<string>  $lines
     * @param  int|null  $cartId  The cart it buys (part of the hash too); null for a purchase a session stored before it was recorded
     */
    public function __construct(
        public string $hash,
        public int $total,
        public string $currency,
        public array $checkout,
        public array $lines,
        public ?int $cartId = null,
    ) {}

    /**
     * @param  array<string, mixed>  $checkout
     * @param  int  $cartTotal  The cart's calculated total, before shipping
     */
    public static function of(Cart $cart, array $checkout, int $cartTotal): self
    {
        $total = $cartTotal + (int) data_get($checkout, 'shipping_option.0.price', 0);
        $currency = strtoupper((string) $cart->currency_code);

        $cartLines = $cart->lines()->get();
        $recipes = StockRecipes::forKeys($cartLines->map(self::sku(...))->all());

        $lines = self::lines($cartLines->map(static function (CartLine $line) use ($recipes): array {
            $recipe = $recipes[self::sku($line)] ?? null;

            return [$line->purchasable_type, $line->purchasable_id, $line->quantity, $line->unit_price_amount, $recipe?->bundle ? $recipe->units : []];
        })->all());

        $hash = hash('sha256', json_encode([
            'cart' => $cart->id,
            'lines' => $lines,
            'coupon' => mb_strtolower(trim((string) $cart->coupon_code)),
            'shipping_address' => self::address((array) data_get($checkout, 'shipping_address', [])),
            'shipping_option' => data_get($checkout, 'shipping_option'),
            'shipping_options_by_shipment' => data_get($checkout, 'shipping_options_by_shipment'),
            'total' => $total,
            'currency' => $currency,
        ], JSON_THROW_ON_ERROR));

        return new self($hash, $total, $currency, $checkout, $lines, (int) $cart->id);
    }

    /**
     * Whether the order holds exactly these items, quantities, unit prices
     * and bundle contents (each item's own record of them). An order is
     * written from the cart refreshed to the catalog: items repriced at an
     * unchanged total would pass a total check.
     */
    public function linesMatch(Order $order): bool
    {
        return $this->lines === self::lines($order->items()->get()->map(static function (OrderItem $item): array {
            $contents = [];

            foreach (BundleContents::stored($item->getAttribute(BundleContents::COLUMN)) ?? [] as $component) {
                $contents[StockRecipe::key($component->type, $component->id)] = $component->quantity;
            }

            return [$item->product_type, $item->product_id, $item->quantity, $item->unit_price_amount, $contents];
        })->all());
    }

    /**
     * What a delivery quote is made for in a checkout state: the receiver
     * (address, destination, pin point) and the picked rates. Another request
     * that saved a different one has superseded the quote.
     *
     * @param  array<string, mixed>  $checkout
     */
    public static function delivery(array $checkout): string
    {
        return hash('sha256', json_encode([
            'shipping_address' => self::address((array) data_get($checkout, 'shipping_address', [])),
            'shipping_option' => data_get($checkout, 'shipping_option') ?: null,
            'shipping_options_by_shipment' => data_get($checkout, 'shipping_options_by_shipment') ?: null,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * The receiver as the buyer confirms it, which is how purchases compare
     * it: blank fields left out, values trimmed, keys sorted, without the
     * address-book row it was picked from. The destination counts as checkout
     * shows it, in the vocabulary of today's destination driver, and without
     * the driver code stamped on it: a provider family shares its ids, and an
     * id no driver reads names no destination. A saved address checkout
     * applied by itself and the same address posted by the form are one
     * receiver.
     *
     * @param  array<string, mixed>  $address
     * @return array<string, mixed>
     */
    public static function address(array $address): array
    {
        $shown = AddressDestination::forDriver($address, resolve(ShippingCapabilities::class)->destinationDriverFamilyCodes());
        $fields = array_filter(
            array_map(static fn (mixed $value): mixed => is_scalar($value) ? trim((string) $value) : $value, Arr::except($shown, ['saved_address_id', AddressDestination::DRIVER])),
            static fn (mixed $value): bool => $value !== null && $value !== '',
        );
        ksort($fields);

        return $fields;
    }

    /**
     * @param  list<array{mixed, mixed, mixed, mixed, array<string, int>}>  $rows  [type, id, quantity, unit price, "type:id" => units in one bundle (none: no bundle)]
     * @return list<string>
     */
    private static function lines(array $rows): array
    {
        $lines = array_map(static function (array $row): string {
            $line = $row[0].':'.$row[1].':'.(int) $row[2].':'.(int) $row[3];

            if ($row[4] === []) {
                return $line;
            }

            ksort($row[4]);

            return $line.'|'.implode(',', array_map(static fn (string $unit, int $units): string => $unit.'*'.$units, array_keys($row[4]), $row[4]));
        }, $rows);
        sort($lines);

        return $lines;
    }

    private static function sku(CartLine $line): string
    {
        return StockRecipe::key((string) $line->purchasable_type, (int) $line->purchasable_id);
    }
}
