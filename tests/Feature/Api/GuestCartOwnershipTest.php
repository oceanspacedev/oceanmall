<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Product;
use App\Models\User;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Cart\Models\Cart;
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
 * A guest request (X-Cart-Token, or a web guest's browser session) reads and
 * writes only a cart its guest still owns: the cart is looked up, held and
 * checked again as held, and the write or the answer happens in that same
 * transaction (CartOwner). A login that adopts the guest cart between the
 * lookup and the write or the answer makes it the account's: the guest
 * request neither writes into it nor shows it.
 *
 * Before (round-24 review, findings 2 and 3): GET /cart?read_only=1 checked
 * the token when it looked the cart up and then read the cart and its lines
 * by id, so a login adopting it in between showed the account's lines to
 * the guest; an ordinary guest add held the token only while it looked the
 * cart up, and wrote the guest's line into the account's cart; and a price
 * or stock refusal left the empty cart the add had created for the token.
 *
 * SQLite has one session: the login is played inside the guest request,
 * right after its lookup of the token's cart (adoptedAfterLookup()).
 * GuestCartTokenPostgresTest replays the add on PostgreSQL with two sessions.
 */
final class GuestCartOwnershipTest extends TestCase
{
    use RefreshDatabase;

    /** The lookup of the token's guest cart (CustomerCart::findGuest()), on SQLite and on PostgreSQL. */
    private const string TOKEN_LOOKUP = 'select * from "sh_carts" where "customer_id" is null and "completed_at" is null and ';

    private const string SESSION_LOOKUP = 'select * from "sh_carts" where "completed_at" is null and "sh_carts"."id" = ?';

    private Product $shirt;

    private Product $mug;

    private Zone $zone;

    private Inventory $inventory;

    private Currency $rupiah;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();

        $this->rupiah = Currency::query()->where('code', 'IDR')->first()
            ?? Currency::factory()->create(['code' => 'IDR', 'name' => 'Rupiah', 'symbol' => 'Rp', 'format' => 'Rp1.234']);
        $country = Country::factory()->create(['cca2' => 'ID']);
        $this->zone = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $this->rupiah->id]);
        $this->zone->countries()->attach($country->id);
        $this->inventory = Inventory::factory()->create(['is_default' => true, 'country_id' => $country->id]);
        Setting::query()->updateOrCreate(['key' => 'default_currency_id'], ['value' => $this->rupiah->id]);
        Cache::flush();

        $this->shirt = $this->product(stock: 20, price: 50000);
        $this->mug = $this->product(stock: 2, price: 30000);
    }

    public function test_a_read_only_read_shows_the_guest_nothing_of_a_cart_a_login_adopted_after_the_lookup(): void
    {
        $token = (string) Str::uuid();
        $guest = $this->guestCartWith($token, [[$this->shirt, 1]]);
        $buyer = User::factory()->create();
        $this->adoptedAfterLookup($guest, $buyer, then: fn (Cart $cart) => $this->fill($cart, [[$this->mug, 2]]));

        $this->withHeader('X-Cart-Token', $token)->getJson('/api/v1/cart?read_only=1')
            ->assertOk()
            ->assertJsonPath('data.id', null)
            ->assertJsonCount(0, 'data.lines');

        $this->assertSame((int) $buyer->id, (int) $guest->fresh()->customer_id, 'The login adopted the cart.');
    }

    public function test_a_guest_cart_read_shows_the_guest_nothing_of_a_cart_a_login_adopted_after_the_lookup(): void
    {
        $token = (string) Str::uuid();
        $guest = $this->guestCartWith($token, [[$this->shirt, 1]]);
        $buyer = User::factory()->create();
        $this->adoptedAfterLookup($guest, $buyer, then: fn (Cart $cart) => $this->fill($cart, [[$this->mug, 2]]));

        $this->withHeader('X-Cart-Token', $token)->getJson('/api/v1/cart')
            ->assertOk()
            ->assertJsonPath('data.id', null)
            ->assertJsonCount(0, 'data.lines');
    }

    public function test_a_guest_add_is_refused_once_a_login_adopted_the_token_cart_after_the_lookup(): void
    {
        $token = (string) Str::uuid();
        $guest = $this->guestCartWith($token, [[$this->shirt, 1]]);
        $buyer = User::factory()->create();
        $this->adoptedAfterLookup($guest, $buyer);

        $this->withHeader('X-Cart-Token', $token)->postJson('/api/v1/cart/items', ['product_id' => $this->mug->id, 'quantity' => 1])
            ->assertStatus(409);

        // SQLite has one session: the stand-in login rolled back with the
        // refused add (GuestCartTokenPostgresTest keeps it, on PostgreSQL).
        $this->assertSame([$this->shirt->id => 1], $this->contents($guest), 'The guest\'s mug is not written into the cart the login adopted.');
    }

    public function test_a_guest_first_add_refused_for_want_of_a_price_leaves_no_cart(): void
    {
        $dollar = Currency::query()->where('code', 'USD')->first()
            ?? Currency::factory()->create(['code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'format' => '$1,234.56']);
        $dollarOnly = $this->product(stock: 5, price: 699, currency: $dollar);

        $this->withHeader('X-Cart-Token', (string) Str::uuid())->postJson('/api/v1/cart/items', ['product_id' => $dollarOnly->id, 'quantity' => 1])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Harga produk belum tersedia.');

        $this->assertSame(0, Cart::query()->count(), 'The refused add leaves no empty cart for the token.');
    }

    public function test_a_guest_first_add_refused_for_its_stock_leaves_no_cart(): void
    {
        $this->withHeader('X-Cart-Token', (string) Str::uuid())->postJson('/api/v1/cart/items', ['product_id' => $this->mug->id, 'quantity' => 5])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Stok tidak mencukupi.');

        $this->assertSame(0, Cart::query()->count(), 'The refused add leaves no empty cart for the token.');
    }

    /**
     * A signed-in app request still sends the device's X-Cart-Token; its
     * write first merges that guest cart into the account (absorb). A write
     * refused afterwards (no stock for it) rolls the merge back with it: the
     * guest cart stays the device's, as it was. Before (round-25 review,
     * finding 3) the merge committed on its own before the add began, so a
     * 422 still handed the guest cart to the account.
     */
    public function test_a_signed_in_add_refused_for_its_stock_leaves_the_device_guest_cart_as_it_was(): void
    {
        $token = (string) Str::uuid();
        $scarce = $this->product(stock: 5, price: 40000);
        $guest = $this->guestCartWith($token, [[$scarce, 1]]);
        $buyer = User::factory()->create();
        Sanctum::actingAs($buyer);

        $this->withHeader('X-Cart-Token', $token)->postJson('/api/v1/cart/items', ['product_id' => $scarce->id, 'quantity' => 9])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Stok tidak mencukupi.');

        $guest->refresh();
        $this->assertNull($guest->customer_id, 'The refused add hands the guest cart to no account.');
        $this->assertSame($token, data_get($guest->metadata, 'guest_token'), 'The guest cart still answers to the device\'s token.');
        $this->assertSame([$scarce->id => 1], $this->contents($guest));
        $this->assertSame(0, Cart::query()->where('customer_id', $buyer->id)->count(), 'The refused add leaves the account no cart.');
    }

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function couponRefusals(): array
    {
        return [
            'an unknown code' => ['NOPE', 'Kode kupon tidak valid.', false],
            'a coupon that takes nothing off' => ['NOLRUPIAH', 'Kupon ini berlaku untuk pembelian minimal 50 barang.', true],
        ];
    }

    /**
     * An app build released before `cart_id` sends a signed-in coupon
     * without it: the write first merges the device's guest cart into the
     * account (absorb), in the write's transaction. A coupon refused
     * afterwards rolls the merge back with it: the guest cart stays the
     * device's. Before (round-26 review, follow-up), the refusal was the
     * callback's answer, the transaction committed, and the 422 still handed
     * the guest cart to the account.
     */
    #[DataProvider('couponRefusals')]
    public function test_a_signed_in_coupon_refused_without_cart_id_leaves_the_device_guest_cart_as_it_was(string $code, string $message, bool $exists): void
    {
        if ($exists) {
            // Fifty units at least: ApplyCartCoupon applies it, finds nothing taken off and refuses it.
            $this->coupon($code, minQuantity: 50);
        }

        $token = (string) Str::uuid();
        $guest = $this->guestCartWith($token, [[$this->shirt, 1]]);
        $buyer = User::factory()->create();
        Sanctum::actingAs($buyer);

        $this->withHeader('X-Cart-Token', $token)->postJson('/api/v1/cart/coupon', ['code' => $code])
            ->assertStatus(422)
            ->assertJsonPath('message', $message);

        $this->assertGuestCartUntouched($guest, $token, [$this->shirt->id => 1]);
        $this->assertSame(0, Cart::query()->where('customer_id', $buyer->id)->count(), 'The refused coupon leaves the account no cart.');
    }

    /**
     * The same build's coupon from an account that has no cart: the write
     * creates the account's cart to apply it to (as before), and the refusal
     * (nothing in it) takes that empty cart back.
     */
    public function test_a_signed_in_coupon_refused_for_an_empty_new_cart_leaves_no_cart(): void
    {
        $buyer = User::factory()->create();
        Sanctum::actingAs($buyer);

        $this->postJson('/api/v1/cart/coupon', ['code' => 'NOPE'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Keranjang masih kosong.');

        $this->assertSame(0, Cart::query()->count(), 'The refused coupon leaves no empty cart behind.');
    }

    /**
     * The same build's quantity change of an account line that can no
     * longer be sold: the refusal rolls back the merge of the device's guest
     * cart it made first.
     */
    public function test_a_signed_in_line_update_refused_as_unavailable_leaves_the_device_guest_cart_as_it_was(): void
    {
        $buyer = User::factory()->create();
        $withdrawn = $this->product(stock: 5, price: 40000);
        $account = Cart::query()->create(['currency_code' => 'IDR', 'zone_id' => $this->zone->id, 'customer_id' => $buyer->id]);
        $this->fill($account, [[$withdrawn, 1]]);
        $line = $account->lines()->sole();
        $withdrawn->forceFill(['published_at' => now()->addWeek()])->save();
        $token = (string) Str::uuid();
        $guest = $this->guestCartWith($token, [[$this->shirt, 1]]);
        Sanctum::actingAs($buyer);

        $this->withHeader('X-Cart-Token', $token)->patchJson('/api/v1/cart/items/'.$line->id, ['quantity' => 2])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Produk dalam keranjang sudah tidak dipublikasikan.');

        $this->assertGuestCartUntouched($guest, $token, [$this->shirt->id => 1]);
        $this->assertSame([$withdrawn->id => 1], $this->contents($account->fresh()), 'The account cart is as it was.');
    }

    /**
     * A login in another tab of the same browser adopts the web guest's
     * session cart while a guest request of that session waits for it: the
     * request neither writes into the account's cart nor shows it. (A
     * session that already holds a customer's cart when the request starts
     * is ended by EndRevokedSession.)
     */
    public function test_a_web_guest_request_neither_writes_nor_shows_a_session_cart_a_login_adopted_after_the_lookup(): void
    {
        $buyer = User::factory()->create();
        $guest = Cart::query()->create(['currency_code' => 'IDR', 'zone_id' => $this->zone->id]);
        $this->fill($guest, [[$this->shirt, 1]]);
        $line = $guest->lines()->sole();
        $session = [(string) config('shopper.cart.session.key', 'shopper_cart') => $guest->id, 'zone_country_code' => 'ID'];
        $this->adoptedAfterLookup($guest, $buyer, then: fn (Cart $cart) => $this->fill($cart, [[$this->mug, 2]]), lookup: self::SESSION_LOOKUP);

        $this->withSession($session)->patch(route('shop.cart.update', $line->id), ['quantity' => 5])
            ->assertSessionHasErrors('cart');

        // SQLite has one session: the stand-in login rolled back with the refused write.
        $this->assertSame([$this->shirt->id => 1], $this->contents($guest), 'The guest\'s quantity is not written into the cart the login adopted.');

        $this->adoptedAfterLookup($guest, $buyer, then: fn (Cart $cart) => $this->fill($cart, [[$this->mug, 2]]), lookup: self::SESSION_LOOKUP);

        $this->withSession($session)->get(route('shop.cart'))
            ->assertOk()
            ->assertInertia(static fn ($page) => $page->where('cart', null)->where('shop.cart_count', 0));
    }

    /**
     * Plays a login that adopts $guest for $buyer (and, with $then, the
     * account filling it) right after the request looked the token's cart
     * up, and before it held it.
     *
     * @param  (Closure(Cart): void)|null  $then
     * @param  string  $lookup  The start of the lookup query: the token's cart (default) or the session's
     */
    private function adoptedAfterLookup(Cart $guest, User $buyer, ?Closure $then = null, string $lookup = self::TOKEN_LOOKUP): void
    {
        $adopted = false;

        DB::listen(static function (QueryExecuted $query) use ($guest, $buyer, $then, $lookup, &$adopted): void {
            if ($adopted || ! str_starts_with($query->sql, $lookup) || ($lookup === self::TOKEN_LOOKUP && ! str_contains($query->sql, 'guest_token'))) {
                return;
            }

            $adopted = true;
            Cart::query()->whereKey($guest->id)->update(['customer_id' => $buyer->id, 'metadata' => null]);

            if ($then !== null) {
                $then($guest);
            }
        });
    }

    /**
     * @param  array<int, int>  $contents
     */
    private function assertGuestCartUntouched(Cart $guest, string $token, array $contents): void
    {
        $guest->refresh();
        $this->assertNull($guest->customer_id, 'The refused write hands the guest cart to no account.');
        $this->assertSame($token, data_get($guest->metadata, 'guest_token'), 'The guest cart still answers to the device\'s token.');
        $this->assertSame($contents, $this->contents($guest));
    }

    private function coupon(string $code, int $minQuantity): Discount
    {
        return Discount::query()->create([
            'code' => $code, 'is_active' => true, 'type' => DiscountType::Percentage, 'value' => 10,
            'apply_to' => DiscountApplyTo::Order->value, 'min_required' => DiscountRequirement::Quantity->value, 'min_required_value' => $minQuantity,
            'eligibility' => DiscountEligibility::Everyone->value, 'usage_limit' => 10, 'total_use' => 0,
            'start_at' => now()->subDay(), 'end_at' => now()->addDay(),
        ]);
    }

    /**
     * @param  list<array{0: Product, 1: int}>  $lines
     */
    private function guestCartWith(string $token, array $lines): Cart
    {
        $cart = Cart::query()->create(['currency_code' => 'IDR', 'zone_id' => $this->zone->id, 'metadata' => ['guest_token' => $token]]);
        $this->fill($cart, $lines);

        return $cart;
    }

    /**
     * @param  list<array{0: Product, 1: int}>  $lines
     */
    private function fill(Cart $cart, array $lines): void
    {
        foreach ($lines as [$product, $quantity]) {
            $cart->lines()->create(['purchasable_type' => $product->getMorphClass(), 'purchasable_id' => $product->id, 'quantity' => $quantity, 'unit_price_amount' => (int) $product->getPrice('IDR')?->amount]);
        }
    }

    private function product(int $stock, int $price, ?Currency $currency = null): Product
    {
        $product = Product::factory()->standard()->create(['published_at' => now()->subDay(), 'weight_value' => 0.5, 'weight_unit' => 'kg']);
        $product->mutateStock($this->inventory->id, $stock);
        Price::query()->create(['priceable_type' => $product->getMorphClass(), 'priceable_id' => $product->id, 'amount' => $price, 'currency_id' => ($currency ?? $this->rupiah)->id]);

        return $product;
    }

    /**
     * @return array<int, int> product id => quantity
     */
    private function contents(Cart $cart): array
    {
        $contents = $cart->lines()->pluck('quantity', 'purchasable_id')->map(static fn (mixed $quantity): int => (int) $quantity)->all();
        ksort($contents);

        return $contents;
    }
}
