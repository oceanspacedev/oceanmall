<?php

declare(strict_types=1);

namespace Tests\Feature\Cpanel;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Component;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Shopper\Core\Enum\DiscountApplyTo;
use Shopper\Core\Enum\DiscountEligibility;
use Shopper\Core\Enum\DiscountRequirement;
use Shopper\Core\Enum\DiscountType;
use Shopper\Core\Models\Discount;
use Tests\TestCase;

/** Staff can edit or switch off a running discount; a new one starts today at the earliest. */
final class DiscountStartDateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureShopperCpanel();
        Carbon::setTestNow('2026-12-25 14:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_a_running_discount_is_switched_off_with_its_past_start_date_kept(): void
    {
        $discount = $this->runningDiscount();

        Livewire::actingAs($this->admin())
            ->test('shopper-slide-overs.discount-form', ['discountId' => $discount->id])
            ->set('data.is_active', false)
            ->call('store')
            ->assertHasNoErrors();

        $discount->refresh();
        $this->assertFalse($discount->is_active);
        $this->assertSame('2026-12-01 09:00:00', $discount->start_at->format('Y-m-d H:i:s'));
    }

    public function test_a_running_discount_cannot_be_moved_to_start_earlier_than_it_did(): void
    {
        $discount = $this->runningDiscount();

        Livewire::actingAs($this->admin())
            ->test('shopper-slide-overs.discount-form', ['discountId' => $discount->id])
            ->set('data.start_at', '2026-11-01 09:00:00')
            ->call('store')
            ->assertHasErrors(['data.start_at']);

        $this->assertSame('2026-12-01 09:00:00', $discount->refresh()->start_at->format('Y-m-d H:i:s'));
    }

    public function test_a_new_discount_cannot_start_before_today(): void
    {
        $this->newDiscount('2026-12-24 09:00:00')->call('store')->assertHasErrors(['data.start_at']);

        $this->assertDatabaseMissing(Discount::class, ['code' => 'BARU10']);
    }

    /** The calendar fills in 00:00 for a day picked, which is past by the time staff pick today. */
    public function test_a_new_discount_can_start_today(): void
    {
        $this->newDiscount('2026-12-25 00:00:00')->call('store')->assertHasNoErrors();

        $this->assertDatabaseHas(Discount::class, ['code' => 'BARU10', 'start_at' => '2026-12-25 00:00:00']);
    }

    /** @return Testable<Component> */
    private function newDiscount(string $startAt): Testable
    {
        return Livewire::actingAs($this->admin())
            ->test('shopper-slide-overs.discount-form')
            ->set('data.code', 'BARU10')
            ->set('data.type', DiscountType::Percentage->value)
            ->set('data.value', 10)
            ->set('data.apply_to', DiscountApplyTo::Order->value)
            ->set('data.eligibility', DiscountEligibility::Everyone->value)
            ->set('data.min_required', DiscountRequirement::None->value)
            ->set('data.start_at', $startAt);
    }

    private function runningDiscount(): Discount
    {
        return Discount::factory()->create([
            'code' => 'JALAN10',
            'is_active' => true,
            'type' => DiscountType::Percentage->value,
            'value' => 10,
            'apply_to' => DiscountApplyTo::Order->value,
            'eligibility' => DiscountEligibility::Everyone->value,
            'min_required' => DiscountRequirement::None->value,
            'start_at' => '2026-12-01 09:00:00',
            'end_at' => '2027-01-31 23:59:00',
        ]);
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->assignRole(config('shopper.admin.roles.admin'));

        return $admin;
    }
}
