<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Models\Product;
use App\Models\User;
use App\Support\CustomerCart;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use RuntimeException;
use Shopper\Cart\CartSessionManager;
use Shopper\Cart\Models\Cart;
use Shopper\Cart\Models\CartLine;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Price;
use Shopper\Core\Models\Zone;
use Tests\TestCase;

/**
 * Login merges the guest cart into the customer's open cart in one
 * transaction that holds both cart rows first (App\Support\CartLock), the
 * lower id first, and reads both carts again once it holds them.
 *
 * Before, the merge read the customer's cart, then copied each guest line
 * with Shopper's CartManager::add() (which locks the line, not the cart, and
 * checks the cart it was handed, not the cart as stored) and deleted the
 * guest cart. An order placed on the customer's cart in between got the guest
 * items added after it was ordered, the guest cart was deleted, and the
 * customer was left with no open cart; a copy that failed was reported and
 * its guest line deleted anyway.
 */
final class LoginMergeTest extends TestCase
{
    use RefreshDatabase;

    private Product $kept;

    private Product $added;

    private Product $third;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $code = shopper_currency();
        $currency = Currency::query()->where('code', $code)->first()
            ?? Currency::factory()->create(['code' => $code, 'name' => $code, 'symbol' => $code, 'format' => '1,234.56']);
        $country = Country::query()->where('cca2', 'ID')->first() ?? Country::factory()->create(['cca2' => 'ID']);
        $zone = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $currency->id]);
        $zone->countries()->attach($country->id);
        $inventory = Inventory::factory()->create(['is_default' => true, 'country_id' => $country->id]);

        [$this->kept, $this->added, $this->third] = array_map(static function () use ($currency, $inventory): Product {
            $product = Product::factory()->standard()->create(['published_at' => now()->subDay()]);
            Price::query()->create(['priceable_type' => $product->getMorphClass(), 'priceable_id' => $product->id, 'amount' => 50000, 'currency_id' => $currency->id]);
            $product->mutateStock($inventory->id, 10);

            return $product;
        }, [1, 2, 3]);

        $this->user = User::factory()->create();
    }

    public function test_an_app_login_merge_into_a_cart_ordered_meanwhile_keeps_the_guest_items_in_an_open_cart(): void
    {
        $customer = $this->cartOf($this->user->id, [$this->kept->id => 1]);
        $guest = $this->cartOf(null, [$this->added->id => 2], $token = (string) Str::uuid());

        $this->onceTheCustomerCartWasRead(static fn () => Cart::query()->whereKey($customer->id)->update(['completed_at' => now()]));
        $this->withHeader('X-Cart-Token', $token)
            ->postJson('/api/v1/auth/login', ['email' => $this->user->email, 'password' => 'password'])
            ->assertOk();

        $this->assertSame([$this->kept->id => 1], $this->linesOf($customer), 'The ordered cart got lines after it was ordered.');
        $open = Cart::query()->where('customer_id', $this->user->id)->whereNull('completed_at')->get();
        $this->assertCount(1, $open, 'The customer has one open cart.');
        $this->assertSame([$this->added->id => 2], $this->linesOf($open->sole()), 'The guest items are in the open cart.');
        $this->assertSame($guest->id, $open->sole()->id, 'The guest cart was adopted.');
    }

    public function test_a_web_login_merge_into_a_cart_ordered_meanwhile_keeps_the_session_cart(): void
    {
        $customer = $this->cartOf($this->user->id, [$this->kept->id => 1]);
        $session = $this->cartOf(null, [$this->added->id => 2]);
        resolve(CartSessionManager::class)->use($session);

        $this->onceTheCustomerCartWasRead(static fn () => Cart::query()->whereKey($customer->id)->update(['completed_at' => now()]));
        resolve(CustomerCart::class)->mergeSessionCart($this->user, $session);

        $this->assertSame([$this->kept->id => 1], $this->linesOf($customer), 'The ordered cart got lines after it was ordered.');
        $current = resolve(CartSessionManager::class)->current();
        $this->assertInstanceOf(Cart::class, $current);
        $this->assertNull($current->completed_at, 'The session keeps an open cart.');
        $this->assertSame($this->user->id, (int) $current->customer_id);
        $this->assertSame([$this->added->id => 2], $this->linesOf($current));
    }

    public function test_a_login_merge_holds_both_carts_lowest_id_first_before_it_reads_or_copies_lines(): void
    {
        $customer = $this->cartOf($this->user->id, [$this->kept->id => 1]);
        $guest = $this->cartOf(null, [$this->added->id => 2, $this->kept->id => 3], $token = (string) Str::uuid());
        $events = $this->record();

        $this->withHeader('X-Cart-Token', $token)
            ->postJson('/api/v1/auth/login', ['email' => $this->user->email, 'password' => 'password'])
            ->assertOk();

        $this->assertSame([$this->kept->id => 4, $this->added->id => 2], $this->linesOf($customer));
        $this->assertFalse(Cart::query()->whereKey($guest->id)->exists(), 'The merged guest cart is gone.');

        // The merge transaction: the one that inserts the copied line.
        $insert = collect($events())->search(static fn (array $event): bool => $event[0] === 'sql' && str_starts_with($event[2], 'insert into "sh_cart_lines"'));
        $this->assertIsInt($insert, 'The merge copied a line.');
        $statements = $this->transactionOf($events(), $insert);

        $lock = '/^select "id" from "sh_carts" where "sh_carts"\."id" = \? limit 1( for update)?$/';
        $this->assertMatchesRegularExpression($lock, $statements[0][2] ?? '', 'The merge holds a cart before anything else.');
        $this->assertMatchesRegularExpression($lock, $statements[1][2] ?? '', 'The merge holds the second cart next.');
        $this->assertSame([min($customer->id, $guest->id), max($customer->id, $guest->id)], [$statements[0][3][0] ?? null, $statements[1][3][0] ?? null], 'The lower cart id is held first.');
    }

    public function test_a_guest_line_the_merge_cannot_copy_stays_in_the_guest_cart(): void
    {
        $customer = $this->cartOf($this->user->id, [$this->kept->id => 1]);
        $guest = $this->cartOf(null, [$this->added->id => 2, $this->third->id => 1], $token = (string) Str::uuid());
        $third = $this->third->id;
        CartLine::creating(static function (CartLine $line) use ($customer, $third): void {
            if ((int) $line->cart_id === $customer->id && (int) $line->purchasable_id === $third) {
                throw new RuntimeException('The copy failed.');
            }
        });

        $this->withHeader('X-Cart-Token', $token)
            ->postJson('/api/v1/auth/login', ['email' => $this->user->email, 'password' => 'password'])
            ->assertOk();

        $this->assertSame([$this->kept->id => 1, $this->added->id => 2], $this->linesOf($customer));
        $this->assertSame([$this->third->id => 1], $this->linesOf($guest), 'The line that was not copied was deleted with the guest cart.');
    }

    /**
     * @param  array<int, int>  $lines  product id => quantity
     */
    private function cartOf(?int $customerId, array $lines, ?string $token = null): Cart
    {
        $cart = Cart::query()->create([
            'currency_code' => shopper_currency(),
            'customer_id' => $customerId,
            'metadata' => $token !== null ? ['guest_token' => $token] : null,
        ]);

        foreach ($lines as $productId => $quantity) {
            $product = Product::query()->findOrFail($productId);
            $cart->lines()->create([
                'purchasable_type' => $product->getMorphClass(),
                'purchasable_id' => $product->id,
                'quantity' => $quantity,
                'unit_price_amount' => 50000,
            ]);
        }

        return $cart;
    }

    /**
     * @return array<int, int> product id => quantity
     */
    private function linesOf(Cart $cart): array
    {
        return CartLine::query()->where('cart_id', $cart->id)->orderBy('id')->pluck('quantity', 'purchasable_id')
            ->map(static fn (mixed $quantity): int => (int) $quantity)->all();
    }

    /**
     * Runs $meanwhile once, on the statement right after the login read the
     * customer's open cart (CustomerCart::findCustomer()).
     */
    private function onceTheCustomerCartWasRead(Closure $meanwhile): void
    {
        $state = 'waiting';

        Event::listen(QueryExecuted::class, static function (QueryExecuted $query) use (&$state, $meanwhile): void {
            if ($state === 'waiting' && str_contains($query->sql, 'exists (select 1 from')) {
                $state = 'read';
            } elseif ($state === 'read') {
                $state = 'done';
                $meanwhile();
            }
        });
    }

    /**
     * @return Closure(): list<array{0: 'begin'|'sql', 1: int, 2?: string, 3?: array<int, mixed>}>
     */
    private function record(): Closure
    {
        $events = [];
        Event::listen(TransactionBeginning::class, static function () use (&$events): void {
            $events[] = ['begin', DB::transactionLevel()];
        });
        Event::listen(QueryExecuted::class, static function (QueryExecuted $query) use (&$events): void {
            $events[] = ['sql', DB::transactionLevel(), $query->sql, $query->bindings];
        });

        return static function () use (&$events): array {
            return $events;
        };
    }

    /**
     * The statements of the outermost transaction (above the test's own)
     * around the statement at $index, from its start to that statement.
     *
     * @param  list<array{0: 'begin'|'sql', 1: int, 2?: string, 3?: array<int, mixed>}>  $events
     * @return list<array{0: 'sql', 1: int, 2: string, 3: array<int, mixed>}>
     */
    private function transactionOf(array $events, int $index): array
    {
        $base = DB::transactionLevel();
        $this->assertGreaterThan($base, $events[$index][1], 'The line copy runs outside a transaction: nothing holds the carts.');

        for ($begin = $index; $begin >= 0; $begin--) {
            if ($events[$begin][0] === 'begin' && $events[$begin][1] === $base + 1) {
                break;
            }
        }

        return array_values(array_filter(array_slice($events, $begin + 1, $index - $begin), static fn (array $event): bool => $event[0] === 'sql'));
    }
}
