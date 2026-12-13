<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Shopper\Cart\Models\Cart;
use Shopper\Cart\Models\CartLineAdjustment;
use Shopper\Core\Enum\DiscountApplyTo;
use Shopper\Core\Enum\DiscountEligibility;
use Shopper\Core\Enum\DiscountRequirement;
use Shopper\Core\Enum\DiscountType;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Discount;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Price;
use Shopper\Core\Models\Setting;
use Shopper\Core\Models\Zone;
use Tests\TestCase;

/**
 * Switching the shipping country drops the cart's coupon and its line
 * adjustments in a transaction that holds the cart row first (CartLock),
 * like every other writer of a cart's coupon and adjustments: an order or a
 * coupon change on the cart is waited for, and a cart ordered meanwhile is
 * left as its order priced it. Before, the switch cleared the coupon and
 * deleted the adjustments in statements of their own.
 */
final class ZoneSwitchCartLockTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();

        $currency = Currency::query()->where('code', 'IDR')->first()
            ?? Currency::factory()->create(['code' => 'IDR', 'name' => 'Rupiah', 'symbol' => 'Rp', 'format' => 'Rp1.234']);
        $indonesia = Country::factory()->create(['cca2' => 'ID']);
        $timorLeste = Country::factory()->create(['cca2' => 'TL']);
        foreach ([$indonesia, $timorLeste] as $country) {
            Zone::factory()->create(['is_enabled' => true, 'currency_id' => $currency->id])->countries()->attach($country->id);
        }
        $inventory = Inventory::factory()->create(['is_default' => true, 'country_id' => $indonesia->id]);
        Setting::query()->updateOrCreate(['key' => 'default_currency_id'], ['value' => $currency->id]);
        Cache::flush();

        $this->product = Product::factory()->standard()->create(['published_at' => now()->subDay(), 'weight_value' => 0.5, 'weight_unit' => 'kg']);
        $this->product->mutateStock($inventory->id, 10);
        Price::query()->create(['priceable_type' => $this->product->getMorphClass(), 'priceable_id' => $this->product->id, 'amount' => 50000, 'currency_id' => $currency->id]);

        Discount::query()->create([
            'code' => 'LAMA10', 'is_active' => true, 'type' => DiscountType::Percentage, 'value' => 10,
            'apply_to' => DiscountApplyTo::Order->value, 'min_required' => DiscountRequirement::None->value,
            'eligibility' => DiscountEligibility::Everyone->value, 'usage_limit' => null, 'total_use' => 0,
            'start_at' => now()->subDay(), 'end_at' => now()->addDay(),
        ]);
    }

    public function test_a_country_switch_drops_the_coupon_and_its_adjustments_while_it_holds_the_cart(): void
    {
        $this->actingAs($buyer = User::factory()->create())->withSession(['zone_country_code' => 'ID']);
        $this->post(route('shop.cart.add'), ['product_id' => $this->product->id, 'quantity' => 1])->assertSessionHasNoErrors();
        $this->post(route('shop.cart.coupon.store'), ['cart_id' => $this->shownCartId(), 'code' => 'LAMA10'])->assertSessionHasNoErrors();
        $cart = Cart::query()->where('customer_id', $buyer->id)->whereNull('completed_at')->sole();
        $this->assertSame(1, CartLineAdjustment::query()->count());

        $events = [];
        Event::listen(TransactionBeginning::class, static function () use (&$events): void {
            $events[] = ['begin', DB::transactionLevel()];
        });
        Event::listen(QueryExecuted::class, static function (QueryExecuted $query) use (&$events): void {
            $events[] = ['sql', DB::transactionLevel(), $query->sql, $query->bindings];
        });

        $this->patch(route('shop.zone.update'), ['cart_id' => $this->shownCartId(), 'country_code' => 'TL'])->assertSessionHasNoErrors();

        $this->assertNull($cart->fresh()->coupon_code);
        $this->assertSame(0, CartLineAdjustment::query()->count());

        $delete = collect($events)->search(static fn (array $event): bool => $event[0] === 'sql' && str_starts_with($event[2], 'delete from "sh_cart_line_adjustments"'));
        $this->assertIsInt($delete, 'The switch deleted the adjustments.');
        $base = DB::transactionLevel();
        $this->assertGreaterThan($base, $events[$delete][1], 'The switch deleted the adjustments outside a transaction: nothing held the cart.');

        for ($begin = $delete; $begin >= 0 && ! ($events[$begin][0] === 'begin' && $events[$begin][1] === $base + 1); $begin--);
        // Only the owner (the customer's users row) and the lookup of its
        // cart come before the cart lock (CartOwner).
        $statements = array_values(array_filter(
            array_slice($events, $begin + 1, $delete - $begin),
            static fn (array $event): bool => $event[0] === 'sql'
                && preg_match('/^select "id" from "users" where "users"\."id" = \? limit 1( for no key update| for update)?$/', $event[2]) !== 1
                && ! (str_starts_with($event[2], 'select * from "sh_carts" where ') && ! str_contains($event[2], ' for update')),
        ));

        $this->assertMatchesRegularExpression('/^select "id" from "sh_carts" where "sh_carts"\."id" = \? limit 1( for update)?$/', $statements[0][2] ?? '', 'The switch holds the cart before it writes.');
        $this->assertSame($cart->id, $statements[0][3][0] ?? null);
        $this->assertContains(true, array_map(static fn (array $statement): bool => str_starts_with($statement[2], 'update "sh_carts"'), $statements), 'The coupon is dropped in the same transaction.');
    }

    /**
     * A login on another tab merged the session's guest cart into the
     * customer's cart and deleted it after the switch looked the session's
     * cart up and before it held it (CartOwner::write()): the switch moves
     * nothing and changes no zone; the page is sent back to reload (the
     * cart it showed is gone). Before round 18 it answered 404
     * (ModelNotFoundException); until round 24 it switched the zone of a
     * session whose cart was no longer the one the page showed.
     */
    public function test_a_country_switch_whose_guest_cart_a_login_merged_meanwhile_moves_nothing(): void
    {
        $guest = Cart::query()->create(['currency_code' => 'IDR']);
        $guest->lines()->create(['purchasable_type' => $this->product->getMorphClass(), 'purchasable_id' => $this->product->id, 'quantity' => 1, 'unit_price_amount' => 50000]);
        $merged = false;

        // Right after the switch looked the session's cart up, before it holds it.
        Event::listen(QueryExecuted::class, static function (QueryExecuted $query) use ($guest, &$merged): void {
            if ($merged || ! str_starts_with($query->sql, 'select * from "sh_carts" where "completed_at" is null and "sh_carts"."id" = ?')) {
                return;
            }

            $merged = true;
            $guest->lines()->delete();
            $guest->delete();
        });

        $this->withSession(['zone_country_code' => 'ID', (string) config('shopper.cart.session.key', 'shopper_cart') => $guest->id])
            ->patch(route('shop.zone.update'), ['cart_id' => $guest->id, 'country_code' => 'TL'])
            ->assertRedirect()
            ->assertSessionHasErrors('cart');

        $this->assertTrue($merged, 'The switch read the session cart.');
        $this->assertSame('ID', session('zone_country_code'));
        // SQLite has one session: the stand-in merge ran inside the switch's
        // transaction and rolled back with it. Nothing was moved.
        $this->assertSame('IDR', Cart::query()->whereKey($guest->id)->value('currency_code'));
        $this->assertNull(Cart::query()->whereKey($guest->id)->value('zone_id'));
    }
}
