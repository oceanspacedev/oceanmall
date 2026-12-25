<?php

declare(strict_types=1);

namespace Tests\Feature\Cpanel;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Core\Enum\DiscountApplyTo;
use Shopper\Core\Enum\DiscountEligibility;
use Shopper\Core\Enum\DiscountRequirement;
use Shopper\Core\Enum\DiscountType;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Discount;
use Shopper\Core\Models\Zone;
use Tests\TestCase;

/** A coupon amount written "25.000" is twenty-five thousand rupiah, never Rp 25. */
final class DiscountAmountTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureShopperCpanel();
        $this->sellInRupiah();
    }

    public function test_rupiah_amounts_are_read_the_indonesian_way(): void
    {
        $this->form(['value' => '25.000', 'min_required' => DiscountRequirement::Price->value, 'min_required_value' => '100.000'])
            ->set('data.usage_number', true)
            ->set('data.usage_limit', '1.000')
            ->call('store')
            ->assertHasNoErrors();

        $discount = Discount::query()->sole();
        $this->assertSame(25000, $discount->value);
        $this->assertSame('100000', $discount->min_required_value);
        $this->assertSame(1000, $discount->usage_limit);
    }

    public function test_amounts_without_a_dot_are_kept(): void
    {
        $this->form(['value' => '1500000', 'min_required' => DiscountRequirement::Price->value, 'min_required_value' => '2000000'])
            ->call('store')
            ->assertHasNoErrors();

        $this->assertSame(1500000, Discount::query()->sole()->value);
        $this->assertSame('2000000', Discount::query()->sole()->min_required_value);
    }

    #[DataProvider('unreadableAmounts')]
    public function test_an_amount_that_cannot_be_read_is_refused(string $typed): void
    {
        $this->form(['value' => $typed])
            ->call('store')
            ->assertHasErrors(['data.value']);

        $this->form(['value' => '5000', 'min_required' => DiscountRequirement::Price->value, 'min_required_value' => $typed])
            ->call('store')
            ->assertHasErrors(['data.min_required_value']);

        $this->assertSame(0, Discount::query()->count());
    }

    /** @return array<string, array{string}> */
    public static function unreadableAmounts(): array
    {
        return [
            'comma between thousands' => ['25,000'],
            'one dot that groups nothing' => ['25.5'],
            'words' => ['dua puluh lima ribu'],
            'more than the column holds' => ['99999999999'],
            'below zero' => ['-5000'],
        ];
    }

    public function test_a_percentage_is_a_whole_number_up_to_a_hundred(): void
    {
        foreach (['10.5', '10,5', '101', '10.000'] as $typed) {
            $this->form(['type' => DiscountType::Percentage->value, 'value' => $typed])
                ->call('store')
                ->assertHasErrors(['data.value']);
        }

        $this->form(['type' => DiscountType::Percentage->value, 'value' => '10'])
            ->call('store')
            ->assertHasNoErrors();

        $this->assertSame(10, Discount::query()->sole()->value);
    }

    public function test_a_saved_rupiah_coupon_opens_and_saves_with_the_same_amounts(): void
    {
        $this->form(['value' => '25.000', 'min_required' => DiscountRequirement::Price->value, 'min_required_value' => '100.000'])->call('store');
        $discount = Discount::query()->sole();

        Livewire::actingAs($this->admin())
            ->test('shopper-slide-overs.discount-form', ['discountId' => $discount->id])
            ->call('store')
            ->assertHasNoErrors();

        $this->assertSame(25000, $discount->refresh()->value);
        $this->assertSame('100000', $discount->min_required_value);
    }

    public function test_a_dollar_zone_keeps_two_decimals(): void
    {
        $usd = Currency::query()->where('code', 'USD')->first() ?? Currency::factory()->create(['code' => 'USD']);
        $zone = Zone::factory()->create(['currency_id' => $usd->id]);

        $this->form(['zone_id' => $zone->id, 'value' => '6.49'])
            ->call('store')
            ->assertHasNoErrors();

        $discount = Discount::query()->sole();
        $this->assertSame(649, $discount->value);

        Livewire::actingAs($this->admin())
            ->test('shopper-slide-overs.discount-form', ['discountId' => $discount->id])
            ->call('store')
            ->assertHasNoErrors();

        $this->assertSame(649, $discount->refresh()->value);
    }

    /** @param  array<string, mixed>  $data */
    private function form(array $data): Testable
    {
        $form = Livewire::actingAs($this->admin())->test('shopper-slide-overs.discount-form');

        foreach ($data + [
            'code' => 'HEMAT',
            'type' => DiscountType::FixedAmount->value,
            'apply_to' => DiscountApplyTo::Order->value,
            'eligibility' => DiscountEligibility::Everyone->value,
            'min_required' => DiscountRequirement::None->value,
            'start_at' => now()->addHour()->format('Y-m-d H:i:s'),
        ] as $field => $value) {
            $form->set('data.'.$field, $value);
        }

        return $form;
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->assignRole(config('shopper.admin.roles.admin'));

        return $admin;
    }
}
