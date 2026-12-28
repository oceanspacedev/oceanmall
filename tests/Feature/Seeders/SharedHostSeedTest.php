<?php

declare(strict_types=1);

namespace Tests\Feature\Seeders;

use App\Models\Product;
use App\Models\User;
use App\Support\DemoAccounts;
use Database\Seeders\StoreConfigSeeder;
use Database\Seeders\TestCustomerSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Shopper\Core\Models\Inventory;
use Tests\TestCase;

/**
 * A shared host outside production (staging runs with APP_ENV=local): its
 * login page is public, so seeding gives no account the password written in
 * the repository, and never puts it back on one that changed it.
 */
final class SharedHostSeedTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Queue::fake();

        // Whatever this checkout's .env says.
        config()->set('app.url', 'https://staging-mall.example.com');
        config()->set('app.admin.email', null);
        config()->set('app.admin.password', null);
    }

    public function test_seeding_creates_no_account_with_the_documented_password(): void
    {
        $this->artisan('db:seed')
            ->assertSuccessful()
            ->expectsOutputToContain('set ADMIN_EMAIL and ADMIN_PASSWORD');
        $this->artisan('db:seed', ['--class' => TestCustomerSeeder::class])
            ->assertSuccessful()
            ->expectsOutputToContain('No test customer created');

        $this->assertSame(0, User::query()->count());

        // The demo store itself is seeded as on a developer's machine.
        $this->assertGreaterThan(0, Product::query()->count());
        $this->assertSame('oceanmall-cirebon', Inventory::query()->where('is_default', true)->sole()->code);
    }

    public function test_the_administrator_comes_from_the_environment_and_keeps_a_changed_password(): void
    {
        config()->set('app.admin.email', 'owner@example.com');
        config()->set('app.admin.password', 'a-long-password-from-the-environment');

        $this->artisan('db:seed')->assertSuccessful();

        $admin = User::query()->sole();
        $this->assertSame('owner@example.com', $admin->email);
        $this->assertTrue($admin->hasRole(config('shopper.admin.roles.admin')));
        $this->assertTrue(Hash::check('a-long-password-from-the-environment', $admin->password));

        $admin->forceFill(['password' => 'changed-in-the-panel'])->save();
        $this->artisan('db:seed', ['--class' => StoreConfigSeeder::class])->assertSuccessful();

        $this->assertTrue(Hash::check('changed-in-the-panel', User::query()->sole()->password));
    }

    public function test_a_demo_account_seeded_earlier_is_reported_and_a_rotated_password_stays(): void
    {
        // The host was seeded when it still counted as a developer's machine.
        config()->set('app.url', 'http://localhost:8000');
        $this->artisan('db:seed')->assertSuccessful();
        $this->artisan('db:seed', ['--class' => TestCustomerSeeder::class])->assertSuccessful();
        $this->assertSame(2, DemoAccounts::exposed()->count());

        config()->set('app.url', 'https://staging-mall.example.com');
        config()->set('app.admin.email', 'owner@example.com');
        config()->set('app.admin.password', 'a-long-password-from-the-environment');

        // Seeding says so, and changes no account by itself.
        $this->artisan('db:seed', ['--class' => StoreConfigSeeder::class])
            ->assertSuccessful()
            ->expectsOutputToContain(DemoAccounts::ADMIN.' still has the password documented')
            ->expectsOutputToContain(DemoAccounts::CUSTOMER.' still has the password documented');
        $this->artisan('db:seed', ['--class' => TestCustomerSeeder::class])
            ->assertSuccessful()
            ->expectsOutputToContain('accounts:demo-passwords --rotate');

        $this->assertSame(2, User::query()->count());
        $this->assertSame(2, DemoAccounts::exposed()->count());

        // Once rotated, seeding again does not put the documented password back.
        $this->artisan('accounts:demo-passwords', ['--rotate' => true])->assertSuccessful();
        $rotated = User::query()->orderBy('id')->pluck('password', 'email')->all();

        $this->artisan('db:seed', ['--class' => StoreConfigSeeder::class])
            ->assertSuccessful()
            ->doesntExpectOutputToContain('still has the password documented');
        $this->artisan('db:seed', ['--class' => TestCustomerSeeder::class])->assertSuccessful();

        $this->assertSame($rotated, User::query()->orderBy('id')->pluck('password', 'email')->all());
        $this->assertTrue(DemoAccounts::exposed()->isEmpty());
    }
}
