<?php

declare(strict_types=1);

namespace Tests\Feature\Seeders;

use App\Models\Product;
use App\Models\User;
use Database\Seeders\TestCustomerSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Shopper\Core\Models\Discount;
use Shopper\Core\Models\Inventory;
use Tests\TestCase;

final class DevelopmentSeedTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Queue::fake();

        // A developer's machine, whatever this checkout's .env says: the demo
        // administrator is seeded on a local development host only.
        config()->set('app.url', 'http://localhost:8000');
    }

    public function test_development_seed_creates_no_buyer(): void
    {
        $this->artisan('db:seed')->assertSuccessful();

        // The demo administrator is the only account.
        $this->assertSame(['admin@oceanmall.test'], User::query()->pluck('email')->all());

        foreach (['orders', 'order_addresses', 'user_addresses', 'carts', 'reviews'] as $table) {
            $this->assertSame(0, DB::table(shopper_table($table))->count(), "{$table} should be empty");
        }

        // The demo store itself is still seeded.
        $this->assertGreaterThan(0, Product::query()->count());
        $this->assertSame(1, Discount::query()->count());
        $this->assertGreaterThan(0, DB::table(shopper_table('payment_methods'))->count());
    }

    public function test_the_default_warehouse_is_seeded_with_its_pin_point(): void
    {
        $this->artisan('db:seed')->assertSuccessful();

        $warehouse = Inventory::query()->where('is_default', true)->sole();

        $this->assertSame('oceanmall-cirebon', $warehouse->code);
        $this->assertEqualsWithDelta(-6.71141, (float) $warehouse->latitude, 0.000001);
        $this->assertEqualsWithDelta(108.54461, (float) $warehouse->longitude, 0.000001);
    }

    public function test_the_test_customer_exists_only_when_its_seeder_is_run_by_name(): void
    {
        $this->artisan('db:seed')->assertSuccessful();
        $this->assertNull(User::findByEmail('customer@oceanmall.test'));

        $this->artisan('db:seed', ['--class' => TestCustomerSeeder::class])->assertSuccessful();
        $this->artisan('db:seed', ['--class' => TestCustomerSeeder::class])->assertSuccessful();

        $customer = User::query()->where('email', 'customer@oceanmall.test')->sole();
        $this->assertTrue($customer->hasRole(config('shopper.admin.roles.user')));
        $this->assertNotNull($customer->email_verified_at);
        $this->assertSame(2, User::query()->count());
    }
}
