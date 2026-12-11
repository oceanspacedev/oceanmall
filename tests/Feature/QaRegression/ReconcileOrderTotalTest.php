<?php

declare(strict_types=1);

namespace Tests\Feature\QaRegression;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderItem;
use Shopper\Core\Models\OrderTaxLine;
use Shopper\Core\Models\TaxZone;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * scripts/qa/reconcile.php checks an order's total against the tax mode its
 * stored tax lines prove: inside the prices, or added on top. When they
 * prove none (both formulas give the same amount, or there are no lines),
 * the order is AMBIGUOUS, neither passed nor flagged, unless its price
 * matches neither total. The script runs as itself, on a database file of
 * its own.
 */
final class ReconcileOrderTotalTest extends TestCase
{
    private string $database;

    protected function setUp(): void
    {
        parent::setUp();

        $this->database = storage_path('framework/testing/reconcile-'.bin2hex(random_bytes(6)).'.sqlite');
        File::ensureDirectoryExists(dirname($this->database));
        File::put($this->database, '');
        // SQLite on every run, PostgreSQL ones included: the script reads this file.
        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', $this->database);
        DB::purge('sqlite');
        $this->artisan('migrate')->assertSuccessful();
    }

    protected function tearDown(): void
    {
        DB::purge('sqlite');
        File::delete($this->database);

        parent::tearDown();
    }

    public function test_an_order_whose_tax_mode_the_lines_do_not_prove_is_ambiguous(): void
    {
        // 0.1% of Rp10.000 is Rp10 inside the price and Rp10 added: the line cannot tell.
        $this->order('ORD-COINCIDE-ADDED', price: 19010, unit: 10000, rate: 0.1, lineTax: 10, shipping: 9000);
        $this->order('ORD-COINCIDE-INSIDE', price: 19000, unit: 10000, rate: 0.1, lineTax: 10, shipping: 9000);
        $this->order('ORD-COINCIDE-NEITHER', price: 19005, unit: 10000, rate: 0.1, lineTax: 10, shipping: 9000);
        $this->order('ORD-TAX-WITHOUT-LINES', price: 116000, unit: 100000, rate: null, lineTax: 5000, shipping: 11000);
        // 11% of Rp111.000: Rp11.000 inside the price, Rp12.210 added. The line proves the mode.
        $this->order('ORD-INSIDE-CHARGED-TWICE', price: 133000, unit: 111000, rate: 11, lineTax: 11000, shipping: 11000);
        $this->order('ORD-INSIDE', price: 122000, unit: 111000, rate: 11, lineTax: 11000, shipping: 11000);
        $this->order('ORD-ADDED', price: 134210, unit: 111000, rate: 11, lineTax: 12210, shipping: 11000);
        $this->order('ORD-UNTAXED', price: 122000, unit: 111000, rate: null, lineTax: 0, shipping: 11000);

        [$exit, $lines] = $this->reconcile();

        $this->assertSame(['ORD-COINCIDE-NEITHER', 'ORD-INSIDE-CHARGED-TWICE'], $this->ordersIn($lines, 'ORDER_TOTAL'), implode("\n", $lines));
        $this->assertSame(['ORD-COINCIDE-ADDED', 'ORD-COINCIDE-INSIDE', 'ORD-TAX-WITHOUT-LINES'], $this->ordersIn($lines, 'AMBIGUOUS'), implode("\n", $lines));
        $this->assertSame(1, $exit);
    }

    public function test_tax_lines_prove_no_mode_while_a_province_has_its_own_tax_zone(): void
    {
        $this->order('ORD-ADDED', price: 134210, unit: 111000, rate: 11, lineTax: 12210, shipping: 11000);
        $this->assertSame([0, []], $this->reconcile());

        TaxZone::query()->create([
            'country_id' => Country::factory()->create()->id,
            'province_code' => 'JK',
            'is_tax_inclusive' => false,
        ]);

        [$exit, $lines] = $this->reconcile();

        $this->assertSame(['ORD-ADDED'], $this->ordersIn($lines, 'AMBIGUOUS'), implode("\n", $lines));
        $this->assertSame(2, $exit);
    }

    /**
     * Shopper stores the tax of the country's zone; checkout charged the
     * province's when the address had one. Rp100.000 with 10% added by the
     * country and 5% added by the province: checkout charged Rp105.000 and the
     * order stores a tax of Rp10.000. Only a price below the untaxed sum is
     * still provably wrong, because a tax is never negative.
     */
    public function test_the_stored_tax_is_not_the_charged_one_while_a_province_has_its_own_tax_zone(): void
    {
        TaxZone::query()->create([
            'country_id' => Country::factory()->create()->id,
            'province_code' => 'JK',
            'is_tax_inclusive' => false,
        ]);
        $this->order('ORD-PROVINCE-ADDED', price: 105000, unit: 100000, rate: 10, lineTax: 10000, shipping: 0);
        $this->order('ORD-PROVINCE-ONLY', price: 105000, unit: 100000, rate: null, lineTax: 0, shipping: 0);
        $this->order('ORD-BELOW-ITEMS', price: 99000, unit: 100000, rate: 10, lineTax: 10000, shipping: 0);

        [$exit, $lines] = $this->reconcile();

        $this->assertSame(['ORD-BELOW-ITEMS'], $this->ordersIn($lines, 'ORDER_TOTAL'), implode("\n", $lines));
        $this->assertSame(['ORD-PROVINCE-ADDED', 'ORD-PROVINCE-ONLY'], $this->ordersIn($lines, 'AMBIGUOUS'), implode("\n", $lines));
        $this->assertSame(1, $exit);
    }

    private function order(string $number, int $price, int $unit, ?float $rate, int $lineTax, int $shipping): void
    {
        $order = Order::factory()->create([
            'number' => $number,
            'status' => 'new',
            'payment_status' => 'pending',
            'price_amount' => $price,
            'tax_amount' => $lineTax,
        ]);
        $item = OrderItem::factory()->create([
            'order_id' => $order->id,
            'quantity' => 1,
            'unit_price_amount' => $unit,
            'tax_amount' => $lineTax,
        ]);
        if ($rate !== null) {
            OrderTaxLine::query()->create([
                'taxable_type' => $item->getMorphClass(),
                'taxable_id' => $item->id,
                'code' => 'PPN',
                'name' => 'PPN',
                'rate' => $rate,
                'amount' => $lineTax,
            ]);
        }
        DB::table('order_shipments')->insert([
            'order_id' => $order->id,
            'inventory_id' => Inventory::factory()->create()->id,
            'cost' => $shipping,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** @return array{int, list<string>} */
    private function reconcile(): array
    {
        $process = new Process(
            [PHP_BINARY, base_path('scripts/qa/reconcile.php'), '--all'],
            base_path(),
            ['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $this->database, 'DB_URL' => ''],
        );
        $process->run();

        $lines = array_values(array_filter(explode("\n", trim($process->getOutput()))));
        $this->assertStringContainsString('order(s) checked on sqlite', $process->getErrorOutput());

        return [(int) $process->getExitCode(), $lines];
    }

    /**
     * @param  list<string>  $lines
     * @return list<string>
     */
    private function ordersIn(array $lines, string $check): array
    {
        $orders = [];
        foreach ($lines as $line) {
            if (preg_match('/^'.$check.' order (\S+):/', $line, $match) === 1) {
                $orders[] = $match[1];
            }
        }
        sort($orders);

        return $orders;
    }
}
