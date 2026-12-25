<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\User;
use App\Support\DemoAccounts;
use Database\Seeders\Concerns\DemoDataOnly;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;

/**
 * The one customer the UAT scripts (scripts/live-*.php, scripts/deploy-*.php)
 * and the Playwright suite sign in as. `php artisan db:seed` creates no buyer,
 * so this runs only by name, where those tools are used:
 *
 *     php artisan db:seed --class=TestCustomerSeeder
 *
 * Its password is documented in the repository, so it is created on a local
 * development host only (App\Support\DemoAccounts). On a shared host
 * (staging) a tester registers, and the scripts are given that login.
 */
final class TestCustomerSeeder extends Seeder
{
    use DemoDataOnly;

    public function run(): void
    {
        if ($this->refuseInProduction()) {
            return;
        }

        if (! DemoAccounts::allowedHere()) {
            $this->command?->warn('No test customer created: its password is documented in the repository and '.config('app.url').' is not a local development host. Register a customer there and give its login to the scripts (DEPLOY_E2E_EMAIL, DEPLOY_E2E_PASSWORD).');

            foreach (DemoAccounts::exposed() as $account) {
                $this->command?->error($account->email.' still has the documented password: run `php artisan accounts:demo-passwords --rotate`.');
            }

            return;
        }

        /** @var string $role */
        $role = config('shopper.admin.roles.user');

        if (Role::query()->where('name', $role)->doesntExist()) {
            $this->command?->warn('No test customer created: roles are missing. Run `php artisan db:seed` first.');

            return;
        }

        /** @var User $customer */
        $customer = User::query()->updateOrCreate(
            ['email' => DemoAccounts::CUSTOMER],
            [
                'first_name' => 'Budi',
                'last_name' => 'Santoso',
                'password' => Hash::make(DemoAccounts::PASSWORD),
                'email_verified_at' => now(),
            ],
        );

        if (! $customer->hasRole($role)) {
            $customer->assignRole($role);
        }

        $this->command?->info('Test customer created ('.DemoAccounts::CUSTOMER.' / '.DemoAccounts::PASSWORD.').');
    }
}
