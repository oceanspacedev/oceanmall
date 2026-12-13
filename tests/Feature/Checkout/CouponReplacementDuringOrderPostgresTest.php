<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Actions\CreateOrder;
use App\DTO\AllocationPlan;
use App\DTO\ShipmentDraft;
use App\Models\CartCheckout;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Shopper\Cart\Exceptions\CartCompletedException;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Enum\DiscountApplyTo;
use Shopper\Core\Enum\DiscountEligibility;
use Shopper\Core\Enum\DiscountRequirement;
use Shopper\Core\Enum\DiscountType;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Discount;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Core\Models\Price;
use Shopper\Core\Models\Zone;
use Symfony\Component\Process\Process;
use Tests\TestCase;
use Throwable;

/**
 * A coupon replacement in another session while an order with the cart's old
 * coupon is being written, on PostgreSQL (two sessions, real row locks).
 *
 * The test's session places the order (coupon LAMA10) and stops right after
 * it rewrote the cart's line adjustments. A second PHP runtime
 * (coupon-replacement-actor.php) then puts BARU20 on the same cart. Before
 * CartLock, the replacement locked BARU20, wrote the cart's coupon and
 * waited for the adjustments the order held, and the order then waited for
 * the cart row the replacement held: PostgreSQL aborted the order with 40P01.
 *
 * What this proves: the replacement waits at its first statement, the cart
 * row lock, while holding nothing; the order commits; the replacement then
 * finds the cart ordered and changes nothing. No session is aborted.
 *
 * PostgreSQL only: SQLite takes no row locks (CartLockOrderTest pins the
 * statement order there). The rows are committed so the other session sees
 * them, and truncated after the test.
 */
final class CouponReplacementDuringOrderPostgresTest extends TestCase
{
    use DatabaseTruncation;

    protected function setUp(): void
    {
        if (getenv('DB_CONNECTION') !== 'pgsql') {
            $this->markTestSkipped('Replays a PostgreSQL row-lock race; SQLite takes no row locks (CartLockOrderTest pins the order).');
        }

        parent::setUp();

        $this->assertSame('pgsql', DB::getDriverName());
        $this->assertContains(DB::connection()->getConfig('host'), ['127.0.0.1', 'localhost', '::1'], 'Only a loopback test database.');
    }

    protected function tearDown(): void
    {
        if ($this->app !== null && DB::getDriverName() === 'pgsql') {
            if (DB::transactionLevel() > 0) {
                DB::rollBack(0);
            }

            $this->truncateTablesForAllConnections();
        }

        parent::tearDown();
    }

    public function test_a_coupon_replaced_while_the_order_is_written_waits_for_the_order(): void
    {
        $code = shopper_currency();
        $currency = Currency::query()->where('code', $code)->first()
            ?? Currency::factory()->create(['code' => $code, 'name' => $code, 'symbol' => $code, 'format' => '1,234.56']);
        $country = Country::query()->where('cca2', 'ID')->first() ?? Country::factory()->create(['cca2' => 'ID']);
        $zone = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $currency->id]);
        $zone->countries()->attach($country->id);
        $inventory = Inventory::factory()->create(['is_default' => true, 'country_id' => $country->id]);
        $product = Product::factory()->standard()->create();
        Price::query()->create(['priceable_type' => $product->getMorphClass(), 'priceable_id' => $product->id, 'amount' => 50000, 'currency_id' => $currency->id]);
        $product->mutateStock($inventory->id, 10);
        $this->coupon('LAMA10', 10);
        $replacement = $this->coupon('BARU20', 20);

        Sanctum::actingAs($buyer = User::factory()->create());
        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'quantity' => 1])->assertOk();
        $this->postJson('/api/v1/cart/coupon', ['code' => 'LAMA10'])->assertOk();
        $cart = Cart::query()->where('customer_id', $buyer->id)->whereNull('completed_at')->firstOrFail();
        $method = PaymentMethod::factory()->create(['driver' => 'manual', 'is_enabled' => true]);
        $checkout = $this->storeCheckout($cart, [
            'shipping_address' => [
                'first_name' => 'Budi', 'last_name' => 'Santoso', 'street_address' => 'Jl. Merdeka 1',
                'postal_code' => '10110', 'city' => 'Jakarta', 'country_id' => $country->id, 'phone_number' => '081234567890',
            ],
            'shipping_option' => [$this->pickedStoreOption($zone, $country->id, 10000)],
            'allocation_plan' => new AllocationPlan([new ShipmentDraft($inventory->id, [[
                'purchasable_type' => $product->getMorphClass(), 'purchasable_id' => $product->id, 'qty' => 1,
            ]])]),
            'payment' => [['id' => $method->id, 'driver' => 'manual', 'title' => 'Transfer']],
        ]);
        $version = CartCheckout::of($cart)->version();
        $this->assertSame(0, DB::transactionLevel(), 'Nothing wraps the order: the other session must see committed rows.');

        $actor = new Process(
            [PHP_BINARY, __DIR__.'/coupon-replacement-actor.php', (string) $cart->id, (string) $replacement->id],
            base_path(),
            $this->actorEnvironment(),
            null,
            60,
        );
        $actorWaitedAt = null;
        $paused = false;

        // Once the order has rewritten the cart's adjustments inside its
        // transaction, start the replacement and hold the order until the
        // replacement's session waits on a lock.
        DB::listen(function (QueryExecuted $query) use ($actor, &$actorWaitedAt, &$paused): void {
            if ($paused || DB::transactionLevel() < 1 || ! str_starts_with($query->sql, 'insert into "sh_cart_line_adjustments"')) {
                return;
            }

            $paused = true;
            $actor->start();
            $actorWaitedAt = $this->lockWaitOf($actor);
        });

        $orderError = null;

        try {
            $order = resolve(CreateOrder::class)->handle($checkout, $cart, null, null, $version);
        } catch (Throwable $e) {
            $orderError = $e;
        }

        $actor->wait();
        $result = $this->lastJsonLine($actor->getOutput());

        $this->assertTrue($paused, 'The order rewrote the adjustments inside its transaction.');
        $this->assertNull($orderError, 'The order was aborted: '.($orderError?->getMessage() ?? ''));
        $this->assertNotSame('40P01', $result['sqlstate'] ?? null, 'The replacement deadlocked with the order: '.($result['message'] ?? ''));
        $this->assertMatchesRegularExpression(
            '/^select "id" from "sh_carts" where "sh_carts"\."id" = (\$1|\d+) limit 1 for update$/',
            (string) $actorWaitedAt,
            'The replacement waits at the cart row, before it locks a discount or touches an adjustment. Actor: '.$actor->getOutput().$actor->getErrorOutput(),
        );
        $this->assertSame(CartCompletedException::class, $result['error'] ?? null, 'The replacement ran after the order and found the cart ordered: '.json_encode($result));
        $this->assertSame('LAMA10', $order->discount_code);
        $this->assertSame(1, Order::query()->count());
        $this->assertSame('LAMA10', $cart->fresh()->coupon_code, 'The ordered cart keeps the coupon it was ordered with.');
    }

    /**
     * The statement the actor's session waits on for a lock; null when it
     * ended (or never waited) within the time allowed.
     */
    private function lockWaitOf(Process $actor): ?string
    {
        $deadline = microtime(true) + 20;
        $pid = null;

        while (microtime(true) < $deadline && $actor->isRunning()) {
            $pid ??= $this->lastJsonLine($actor->getOutput())['pid'] ?? null;

            if ($pid !== null) {
                $row = DB::selectOne('select wait_event_type, query from pg_stat_activity where pid = ?', [$pid]);

                if ($row !== null && $row->wait_event_type === 'Lock') {
                    return (string) $row->query;
                }
            }

            usleep(50_000);
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function lastJsonLine(string $output): array
    {
        $lines = array_values(array_filter(array_map(trim(...), explode("\n", $output))));
        $decoded = $lines === [] ? null : json_decode((string) end($lines), true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * The test's own database for the other runtime.
     *
     * @return array<string, string>
     */
    private function actorEnvironment(): array
    {
        $config = DB::connection()->getConfig();

        return [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'pgsql',
            'DB_HOST' => (string) $config['host'],
            'DB_PORT' => (string) $config['port'],
            'DB_DATABASE' => (string) $config['database'],
            'DB_USERNAME' => (string) $config['username'],
            'DB_PASSWORD' => (string) $config['password'],
            'DB_URL' => '',
            'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
        ];
    }

    private function coupon(string $code, int $percent): Discount
    {
        return Discount::query()->create([
            'code' => $code, 'is_active' => true, 'type' => DiscountType::Percentage, 'value' => $percent,
            'apply_to' => DiscountApplyTo::Order->value, 'min_required' => DiscountRequirement::None->value,
            'eligibility' => DiscountEligibility::Everyone->value, 'usage_limit' => null, 'total_use' => 0,
            'start_at' => now()->subDay(), 'end_at' => now()->addDay(),
        ]);
    }
}
