<?php

declare(strict_types=1);

namespace Tests\Feature\Cpanel;

use App\Livewire\Shopper\Pages\Settings\Carriers;
use App\Livewire\Shopper\Pages\Settings\PaymentMethods;
use App\Models\User;
use App\Support\ActiveProvider;
use App\Support\OperatorSwitch;
use Filament\Actions\Action;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;
use Shopper\Core\Models\Setting;
use Shopper\Payment\Drivers\ManualDriver;
use Shopper\Payment\Facades\Payment;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * A-CP-06: the active-provider switch saved a family with no key (Stripe,
 * USPS). Once saved it wins over env, so checkout stopped offering online
 * payment or couriers at once, with no confirmation and no trail.
 */
final class ProviderSwitchTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureShopperCpanel();
        $this->admin = User::factory()->create(['email' => 'owner@example.com']);
        Role::query()->firstOrCreate(['name' => config('shopper.admin.roles.admin'), 'guard_name' => 'web']);
        $this->admin->assignRole(config('shopper.admin.roles.admin'));

        Payment::extend('gate-a', static fn (): ManualDriver => new ManualDriver);
        config()->set('shopper.payment.drivers.gate-a.enabled', true);
    }

    public function test_a_payment_provider_without_credentials_cannot_be_selected(): void
    {
        $this->assertNotContains('stripe', ActiveProvider::configuredFamilies(OperatorSwitch::PAYMENT));

        Livewire::actingAs($this->admin)->test(PaymentMethods::class)
            ->callTableAction('switchProvider', data: ['provider' => 'stripe']);

        $this->assertNull($this->setting('active_payment_provider'));
        $this->assertNotSame('stripe', ActiveProvider::family(OperatorSwitch::PAYMENT));
    }

    public function test_a_shipping_provider_without_credentials_cannot_be_selected(): void
    {
        $this->assertNotContains('usps', ActiveProvider::configuredFamilies(OperatorSwitch::SHIPPING));

        Livewire::actingAs($this->admin)->test(Carriers::class)
            ->callTableAction('switchProvider', data: ['provider' => 'usps']);

        $this->assertNull($this->setting('active_shipping_provider'));
        $this->assertNotSame('usps', ActiveProvider::family(OperatorSwitch::SHIPPING));
    }

    public function test_switching_to_a_configured_provider_is_confirmed_and_logged(): void
    {
        config()->set('shopper.payment.provider', 'none');
        Log::spy();

        Livewire::actingAs($this->admin)->test(PaymentMethods::class)
            ->assertTableActionExists('switchProvider', static fn (Action $action): bool => $action->isConfirmationRequired())
            ->callTableAction('switchProvider', data: ['provider' => 'gate-a'])
            ->assertHasNoTableActionErrors();

        $this->assertSame('gate-a', $this->setting('active_payment_provider'));
        $this->assertSame('gate-a', ActiveProvider::family(OperatorSwitch::PAYMENT));
        Log::shouldHaveReceived('notice')->once()->withArgs(fn (string $message, array $context): bool => $context === [
            'section' => OperatorSwitch::PAYMENT,
            'from' => 'none',
            'to' => 'gate-a',
            'user_id' => $this->admin->id,
            'user_email' => 'owner@example.com',
        ]);
    }

    public function test_switching_shipping_to_no_provider_is_allowed(): void
    {
        Livewire::actingAs($this->admin)->test(Carriers::class)
            ->assertTableActionExists('switchProvider', static fn (Action $action): bool => $action->isConfirmationRequired())
            ->callTableAction('switchProvider', data: ['provider' => 'none'])
            ->assertHasNoTableActionErrors();

        $this->assertSame('none', $this->setting('active_shipping_provider'));
        $this->assertSame('manual', ActiveProvider::family(OperatorSwitch::SHIPPING));
    }

    private function setting(string $key): ?string
    {
        $value = Setting::query()->where('key', $key)->value('value');

        return is_string($value) ? $value : null;
    }
}
