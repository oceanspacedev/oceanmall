<?php

declare(strict_types=1);

namespace Tests\Feature\Cpanel;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Staff suspend a customer's account from the customer page, and lift it again. */
final class CustomerSuspensionTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureShopperCpanel();
        foreach (['user', 'manager'] as $role) {
            Role::query()->firstOrCreate(['name' => config("shopper.admin.roles.{$role}"), 'guard_name' => 'web']);
        }
        $this->customer = $this->account('user', ['email' => 'pelanggan@example.com', 'password' => 'Rahasia-123!']);
    }

    public function test_a_suspended_customer_is_signed_out_refused_and_let_back_in_once_lifted(): void
    {
        $token = $this->login()->assertOk()->json('token');
        $admin = $this->account('admin');

        $this->page($admin)
            ->assertSee('Tangguhkan')
            ->assertDontSee('Aktifkan kembali')
            ->callAction('suspend')
            ->assertNotified('Akun pelanggan ditangguhkan dan sesinya diakhiri.')
            ->assertSee('Aktifkan kembali');

        $this->assertTrue($this->customer->refresh()->isSuspended());
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->login()->assertStatus(403);

        $this->page($admin)
            ->assertSee('Ditangguhkan')
            ->callAction('reactivate')
            ->assertNotified('Akun pelanggan diaktifkan kembali.')
            ->assertDontSee('Aktifkan kembali');

        $this->assertFalse($this->customer->refresh()->isSuspended());
        $this->login()->assertOk();
    }

    public function test_a_confirmed_suspension_stands_when_a_colleague_suspended_the_customer_meanwhile(): void
    {
        $page = $this->page($this->account('admin'))->mountAction('suspend');
        $this->customer->suspend();

        $page->callMountedAction()->assertNotified('Akun pelanggan ditangguhkan dan sesinya diakhiri.');

        $this->assertTrue($this->customer->refresh()->isSuspended());
    }

    public function test_the_customer_list_shows_and_filters_suspended_accounts(): void
    {
        $active = $this->account('user');
        $this->customer->suspend();

        Livewire::actingAs($this->account('admin'))
            ->test(config('shopper.components.customer.pages.customer-index'))
            ->assertTableColumnStateSet('account_status', 'Ditangguhkan', $this->customer)
            ->assertTableColumnStateSet('account_status', 'Aktif', $active)
            ->filterTable('suspended_at', true)
            ->assertCanSeeTableRecords([$this->customer])
            ->assertCanNotSeeTableRecords([$active]);
    }

    public function test_staff_without_the_edit_permission_cannot_suspend(): void
    {
        $reader = $this->account('user');
        $reader->givePermissionTo(['access_dashboard', 'read_customers']);

        $this->page($reader)->assertActionHidden('suspend')->assertActionHidden('reactivate');
    }

    public function test_a_staff_account_is_not_suspended_here_nor_let_back_in(): void
    {
        $admin = $this->account('admin');
        $this->customer->assignRole(config('shopper.admin.roles.manager'));
        $this->page($admin)->assertActionHidden('suspend')->assertActionHidden('reactivate');

        $this->customer->suspend();
        $this->page($admin)->assertActionHidden('suspend')->assertActionHidden('reactivate');
    }

    public function test_an_anonymized_account_cannot_be_suspended(): void
    {
        $this->customer->update(['email' => 'anonymized_1_abc@anonymized.local']);

        $this->page($this->account('admin'))->assertActionHidden('suspend')->assertActionHidden('reactivate');
    }

    public function test_a_staff_account_is_not_anonymized_here(): void
    {
        $admin = $this->account('admin');
        $page = $this->page($admin)->assertActionVisible('anonymize')->mountAction('anonymize');

        // The customer is also given a staff role while the dialog is open.
        $this->customer->assignRole(config('shopper.admin.roles.manager'));
        $page->callMountedAction();
        // What a page opened before would send.
        $this->page($admin)->assertActionHidden('anonymize')->call('mountAction', 'anonymize')->call('callMountedAction');

        $this->customer->refresh();
        $this->assertFalse($this->customer->isAnonymized());
        $this->assertSame('pelanggan@example.com', $this->customer->email);
    }

    public function test_an_anonymized_account_is_not_anonymized_again(): void
    {
        $this->customer->update(['email' => $email = 'anonymized_1_abc@anonymized.local']);

        $this->page($this->account('admin'))->assertActionHidden('anonymize')->call('mountAction', 'anonymize')->call('callMountedAction');

        $this->assertSame($email, $this->customer->refresh()->email);
    }

    private function page(User $staff): Testable
    {
        return Livewire::actingAs($staff)->test(config('shopper.components.customer.pages.customer-show'), ['user' => $this->customer->id]);
    }

    private function login(): TestResponse
    {
        return $this->postJson('/api/v1/auth/login', ['email' => 'pelanggan@example.com', 'password' => 'Rahasia-123!', 'device_name' => 'HP']);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function account(string $role, array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $user->assignRole(config("shopper.admin.roles.{$role}"));

        return $user;
    }
}
