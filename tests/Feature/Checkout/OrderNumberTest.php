<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Models\Product;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Shopper\Core\Models\Carrier;
use Shopper\Core\Models\CarrierOption;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Core\Models\Price;
use Shopper\Core\Models\Zone;
use stdClass;
use Tests\TestCase;

/**
 * An order placed through checkout is numbered from its own id, as
 * shopper.orders.generator formats it, and no two orders share a number.
 *
 * Before, generate_number() counted from the newest order it could read:
 * checkouts that ran at the same time read the same newest order and took
 * the same number (8 buyers shared ORD-20261217-000096 in a QA run), and an
 * order placed after the newest one was deleted took that order's number.
 * OrderNumberPostgresTest replays the race with two sessions.
 */
final class OrderNumberTest extends TestCase
{
    use RefreshDatabase;

    private CarrierOption $option;

    private PaymentMethod $payment;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();

        $currency = $this->sellInRupiah();
        $country = Country::query()->where('cca2', 'ID')->first() ?? Country::factory()->create(['cca2' => 'ID']);
        $zone = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $currency->id]);
        $zone->countries()->attach($country->id);
        $carrier = Carrier::query()->create(['name' => 'Kurir Toko', 'slug' => 'manual', 'driver' => 'manual', 'is_enabled' => true]);
        $zone->carriers()->attach($carrier->id);
        $this->option = CarrierOption::query()->create(['carrier_id' => $carrier->id, 'zone_id' => $zone->id, 'name' => 'Reguler', 'price' => 15000, 'is_enabled' => true]);
        $this->payment = PaymentMethod::factory()->create(['title' => 'Transfer Bank', 'slug' => 'bank-transfer', 'driver' => 'manual', 'is_enabled' => true]);
        $zone->paymentMethods()->attach($this->payment->id);
        $inventory = Inventory::factory()->create(['is_default' => true, 'country_id' => $country->id]);

        $this->product = Product::factory()->standard()->create(['published_at' => now()->subDay(), 'weight_value' => 0.5, 'weight_unit' => 'kg']);
        $this->product->mutateStock($inventory->id, 10);
        Price::query()->create(['priceable_type' => $this->product->getMorphClass(), 'priceable_id' => $this->product->id, 'amount' => 50000, 'currency_id' => $currency->id]);
    }

    public function test_an_order_is_numbered_from_its_own_id(): void
    {
        $order = $this->placeOrder();

        $this->assertSame('ORD-'.date('Ymd').'-'.str_pad((string) $order->id, 6, '0', STR_PAD_LEFT), $order->number);
    }

    public function test_the_generator_settings_shape_the_number(): void
    {
        config(['shopper.orders.generator' => [
            'prefix' => 'OM',
            'separator' => '/',
            'date_format' => null,
            'start_sequence_from' => 1000,
            'pad_length' => 8,
            'pad_string' => '0',
        ]]);

        $order = $this->placeOrder();

        $this->assertSame('OM/'.str_pad((string) (999 + $order->id), 8, '0', STR_PAD_LEFT), $order->number);
    }

    public function test_an_order_placed_after_the_newest_one_was_deleted_gets_a_number_of_its_own(): void
    {
        $deleted = $this->placeOrder();
        $deleted->delete();

        $order = $this->placeOrder();

        $this->assertNotSame($deleted->number, $order->number);
        $this->assertSame('ORD-'.date('Ymd').'-'.str_pad((string) $order->id, 6, '0', STR_PAD_LEFT), $order->number);
    }

    public function test_a_number_already_taken_gets_the_order_id_appended(): void
    {
        $typedIn = Order::factory()->create(['status' => 'new', 'payment_status' => 'pending']);
        $next = $typedIn->id + 1;
        $taken = 'ORD-'.date('Ymd').'-'.str_pad((string) $next, 6, '0', STR_PAD_LEFT);
        $typedIn->update(['number' => $taken]);

        $order = $this->placeOrder();

        $this->assertSame($next, $order->id);
        $this->assertSame($taken.'-'.$next, $order->number);
        $this->assertSame($taken, $typedIn->fresh()->number);
    }

    public function test_the_next_free_number_is_taken_when_the_one_with_the_id_is_taken_too(): void
    {
        $typedIn = Order::factory()->create(['status' => 'new', 'payment_status' => 'pending']);
        $typedInWithId = Order::factory()->create(['status' => 'new', 'payment_status' => 'pending']);
        $next = $typedInWithId->id + 1;
        $taken = 'ORD-'.date('Ymd').'-'.str_pad((string) $next, 6, '0', STR_PAD_LEFT);
        $typedIn->update(['number' => $taken]);
        $typedInWithId->update(['number' => $taken.'-'.$next]);

        $order = $this->placeOrder();

        $this->assertSame($next, $order->id);
        $this->assertSame($taken.'-'.$next.'R2', $order->number);
    }

    /**
     * With a 28-character prefix and pad_string "3", truncating "-{id}-{attempt}"
     * let one order's retry candidate equal the next order's first fallback
     * candidate (e.g. P(28)-3-4 for both ids 3 and 4). Retry suffixes end in
     * "R{attempt}" so distinct ids never alias each other's candidates.
     */
    public function test_repeated_fallback_collisions_under_truncation_never_alias_another_orders_candidate(): void
    {
        $seed1 = Order::factory()->create(['status' => 'new', 'payment_status' => 'pending']);
        $seed2 = Order::factory()->create(['status' => 'new', 'payment_status' => 'pending']);
        $firstId = $seed2->id + 1;
        $secondId = $seed2->id + 2;
        $padLength = strlen((string) $secondId) + 1;
        $prefix = str_repeat('P', 32 - 1 - $padLength); // base "{prefix}-{pad}{id}" is 32 chars

        // Occupy $firstId's attempt-1 candidate and legacy "-{id}-2" collision:
        // $firstId must advance to "-{id}R2" and never alias $secondId's "-{secondId}".
        $firstNumber = $prefix.'-'.str_pad((string) $firstId, $padLength, '3', STR_PAD_LEFT);
        $firstSuffix = '-'.$firstId;
        $legacyRetrySuffix = '-'.$firstId.'-2';
        $seed1->update(['number' => substr($firstNumber, 0, 32 - strlen($firstSuffix)).$firstSuffix]);
        $seed2->update(['number' => substr($firstNumber, 0, 32 - strlen($legacyRetrySuffix)).$legacyRetrySuffix]);

        $this->generate(prefix: $prefix, pad: '3', padLength: $padLength, startFrom: 1);
        $first = $this->placeOrder();
        $second = $this->placeOrder();

        $expectedFirstSuffix = '-'.$firstId.'R2';
        $secondNumber = $prefix.'-'.str_pad((string) $secondId, $padLength, '3', STR_PAD_LEFT);
        $expectedSecondSuffix = '-'.$secondId;
        $this->assertSame([$firstId, $secondId], [$first->id, $second->id]);
        $this->assertSame(substr($firstNumber, 0, 32 - strlen($expectedFirstSuffix)).$expectedFirstSuffix, $first->number);
        $this->assertSame(substr($secondNumber, 0, 32 - strlen($expectedSecondSuffix)).$expectedSecondSuffix, $second->number);
        $this->assertNotSame($first->number, $second->number);
        $this->assertLessThanOrEqual(32, strlen($first->number));
        $this->assertLessThanOrEqual(32, strlen($second->number));

        // With non-1 start_sequence_from and a full-width 32-character base number,
        // a truncated first fallback uses "-{id}R1" so it cannot alias another order's base number.
        $blocker = Order::factory()->create(['status' => 'new', 'payment_status' => 'pending']);
        $actualNextId = $blocker->id + 1;
        $startNonOne = 10;
        $seq = str_pad((string) ($startNonOne - 1 + $actualNextId), 2, '0', STR_PAD_LEFT);
        $prefixExact = str_repeat('Q', 32 - 1 - strlen($seq));
        $blocker->update(['number' => $prefixExact.'-'.$seq]);

        $this->generate(prefix: $prefixExact, pad: '0', padLength: 2, startFrom: $startNonOne);
        $truncated = $this->placeOrder();

        $this->assertSame($actualNextId, $truncated->id);
        $this->assertStringEndsWith('-'.$actualNextId.'R1', $truncated->number);
        $this->assertLessThanOrEqual(32, strlen($truncated->number));
    }

    /**
     * When start_sequence_from - 1 + id overflows PHP_INT_MAX into a float,
     * consecutive ids format to identical scientific-notation strings. The id
     * suffix must always be appended so concurrent orders never alias.
     */
    public function test_integer_overflow_in_sequence_arithmetic_always_appends_the_order_id(): void
    {
        Order::factory()->create(['status' => 'new', 'payment_status' => 'pending']);

        $this->generate(prefix: 'ORD', pad: '0', padLength: 6, startFrom: PHP_INT_MAX);
        $first = $this->placeOrder();
        $second = $this->placeOrder();

        $this->assertStringEndsWith('-'.$first->id, $first->number);
        $this->assertStringEndsWith('-'.$second->id, $second->number);
        $this->assertNotSame($first->number, $second->number);
        $this->assertLessThanOrEqual(32, strlen($first->number));
        $this->assertLessThanOrEqual(32, strlen($second->number));
    }

    /**
     * sh_orders.number holds 32 characters (MySQL and PostgreSQL refuse a
     * longer one): the number is cut at its end and the suffix kept whole.
     */
    public function test_a_number_longer_than_the_column_is_cut_and_keeps_the_id(): void
    {
        $this->generate(prefix: str_repeat('P', 25));
        $typedIn = Order::factory()->create(['status' => 'new', 'payment_status' => 'pending']);
        $next = $typedIn->id + 1;
        $taken = str_repeat('P', 25).'-'.str_pad((string) $next, 6, '0', STR_PAD_LEFT);
        $typedIn->update(['number' => $taken]);

        $taking = $this->placeOrder();

        $this->assertSame(32, strlen($taken));
        $this->assertSame($next, $taking->id);
        $this->assertSame(substr($taken, 0, 32 - strlen('-'.$next)).'-'.$next, $taking->number);

        $this->generate(prefix: str_repeat('Q', 26));

        $long = $this->placeOrder();

        $this->assertSame(substr(str_repeat('Q', 26).'-'.str_pad((string) $long->id, 6, '0', STR_PAD_LEFT), 0, 32 - strlen('-'.$long->id)).'-'.$long->id, $long->number);
        $this->assertLessThanOrEqual(32, strlen($long->number));
    }

    /**
     * Padded with "1", the sequences 1 and 11 both give "11": two orders
     * placed at the same time would both take it. The id always follows.
     */
    public function test_a_pad_string_other_than_zero_always_appends_the_id(): void
    {
        $next = Order::factory()->create(['status' => 'new', 'payment_status' => 'pending'])->id + 1;

        $this->generate(pad: '1', padLength: 2, startFrom: 2 - $next);
        $first = $this->placeOrder();
        $this->generate(pad: '1', padLength: 2, startFrom: 11 - $next);
        $second = $this->placeOrder();

        $this->assertSame([$next, $next + 1], [$first->id, $second->id], 'The sequences were 1 and 11.');
        $this->assertSame('11-'.$first->id, $first->number);
        $this->assertSame('11-'.$second->id, $second->number);
    }

    public function test_the_database_refuses_a_second_order_with_the_same_number(): void
    {
        Order::factory()->create(['number' => 'ORD-SHARED']);

        $this->expectException(UniqueConstraintViolationException::class);

        Order::factory()->create(['number' => 'ORD-SHARED']);
    }

    /**
     * The upgrade of a store whose checkouts already shared numbers: the
     * first order keeps the number, every later one gets its id appended and
     * keeps the number it had in its metadata.
     */
    public function test_the_upgrade_keeps_a_shared_number_on_the_first_order_and_renumbers_the_rest(): void
    {
        $migration = require database_path('migrations/2026_12_17_000100_enforce_unique_order_number.php');
        $shared = 'ORD-20261217-000096';
        $long = str_repeat('L', 32);
        $ids = [];
        $create = static function (string $number, ?array $metadata = null) use (&$ids): Order {
            $order = Order::factory()->create(['number' => $number, 'metadata' => $metadata === null ? null : json_encode($metadata)]);
            $ids[] = $order->id;

            return $order;
        };

        try {
            $migration->down();

            $first = $create($shared);
            $second = $create($shared, ['checkout_totals' => ['shipping' => 15000, 'tax_inclusive' => true], 'xendit' => new stdClass]);
            $third = $create($shared);
            $typedIn = $create($shared.'-'.$second->id);
            $longFirst = $create($long);
            $longSecond = $create($long);
            $caseUpper = $create('ORD-CASE');
            $caseMixed = $create('Ord-Case');
            $caseLower = $create('ord-case');

            $migration->up();

            $this->assertSame($shared, $first->fresh()->number);
            $this->assertSame($shared.'-'.$second->id.'-2', $second->fresh()->number, 'Its first choice was taken.');
            $this->assertSame($shared.'-'.$third->id, $third->fresh()->number);
            $this->assertSame($shared.'-'.$second->id, $typedIn->fresh()->number);
            $this->assertSame($long, $longFirst->fresh()->number);
            $this->assertSame(substr($long, 0, 32 - strlen('-'.$longSecond->id)).'-'.$longSecond->id, $longSecond->fresh()->number);

            if (DB::getDriverName() === 'mysql') {
                $this->assertSame('ORD-CASE', $caseUpper->fresh()->number);
                $this->assertSame('Ord-Case-'.$caseMixed->id, $caseMixed->fresh()->number);
                $this->assertSame('ord-case-'.$caseLower->id, $caseLower->fresh()->number);
                $this->assertSame('Ord-Case', $caseMixed->fresh()->renumbered_from);
                $this->assertSame('ord-case', $caseLower->fresh()->renumbered_from);
            } else {
                $this->assertSame('ORD-CASE', $caseUpper->fresh()->number);
                $this->assertSame('Ord-Case', $caseMixed->fresh()->number);
                $this->assertSame('ord-case', $caseLower->fresh()->number);
            }

            $this->assertNull($first->fresh()->renumbered_from);
            $this->assertNull($first->fresh()->metadata);
            $this->assertSame($shared, $second->fresh()->renumbered_from);
            $this->assertSameJson(
                ['checkout_totals' => ['shipping' => 15000, 'tax_inclusive' => true], 'xendit' => []],
                json_decode((string) $second->fresh()->metadata, true),
            );
            $this->assertEquals(new stdClass, json_decode((string) $second->fresh()->metadata, false)->xendit, 'Migration does not touch metadata, so an empty object stays {}.');
            $this->assertSame($shared, $third->fresh()->renumbered_from);
            $this->assertNull($third->fresh()->metadata);
            $this->assertSame($long, $longSecond->fresh()->renumbered_from);
        } finally {
            // MySQL commits on DDL: these rows would outlive the test there.
            DB::table(shopper_table('orders'))->whereIn('id', $ids)->delete();
        }
    }

    private function generate(?string $prefix = null, string $pad = '0', int $padLength = 6, int $startFrom = 1): void
    {
        config(['shopper.orders.generator' => [
            'prefix' => $prefix,
            'separator' => '-',
            'date_format' => null,
            'start_sequence_from' => $startFrom,
            'pad_length' => $padLength,
            'pad_string' => $pad,
        ]]);
    }

    private function placeOrder(): Order
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/v1/cart/items', ['product_id' => $this->product->id, 'quantity' => 1])->assertOk();
        $this->postJson('/api/v1/checkout/shipping-address', [
            'first_name' => 'Budi', 'last_name' => 'Santoso', 'street_address' => 'Jl. Merdeka 1',
            'postal_code' => '45153', 'city' => 'Cirebon', 'state' => 'Jawa Barat', 'phone_number' => '081234567890',
        ])->assertOk();
        $this->postJson('/api/v1/checkout/shipping-option', ['service_code' => (string) $this->option->id])->assertOk();
        $placed = $this->postJson('/api/v1/checkout/place-order', ['payment_method_id' => $this->payment->id])->assertCreated();
        $order = Order::query()->findOrFail($placed->json('data.order_id'));
        $this->assertSame($order->number, $placed->json('data.number'), 'The buyer is told the number the order keeps.');

        return $order;
    }
}
