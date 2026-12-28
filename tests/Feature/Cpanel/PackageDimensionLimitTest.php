<?php

declare(strict_types=1);

namespace Tests\Feature\Cpanel;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Core\Models\ProductVariant;
use Tests\TestCase;

/** A negative or too large weight or dimension is refused in its field instead of failing with a 500. */
final class PackageDimensionLimitTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string, string, string}> */
    public static function refusedValues(): array
    {
        return [
            'negative weight' => ['weight_value', '-1', 'min'],
            'huge weight' => ['weight_value', '999999999999', 'max'],
            'negative width' => ['width_value', '-5', 'min'],
            'huge depth' => ['depth_value', '100000000', 'max'],
        ];
    }

    #[DataProvider('refusedValues')]
    public function test_the_product_shipping_form_refuses_it(string $field, string $value, string $rule): void
    {
        $product = Product::factory()->create(['weight_value' => 0.25]);

        Livewire::actingAs($this->admin())
            ->test('shopper-products.form.shipping', ['product' => $product])
            ->set("data.{$field}", $value)
            ->call('store')
            ->assertHasErrors(["data.{$field}" => $rule]);

        $this->assertEquals(0.25, $product->refresh()->weight_value);
    }

    #[DataProvider('refusedValues')]
    public function test_the_variant_form_refuses_it(string $field, string $value, string $rule): void
    {
        $product = Product::factory()->create();
        $variant = ProductVariant::factory()->create(['product_id' => $product->id]);

        Livewire::actingAs($this->admin())
            ->test('shopper-slide-overs.update-variant', ['variant' => $variant, 'product' => $product])
            ->set("data.{$field}", $value)
            ->call('save')
            ->assertHasErrors(["data.{$field}" => $rule]);
    }

    public function test_a_weight_in_range_is_saved(): void
    {
        $product = Product::factory()->create();

        Livewire::actingAs($this->admin())
            ->test('shopper-products.form.shipping', ['product' => $product])
            ->set('data.weight_value', '1.5')
            ->call('store')
            ->assertHasNoErrors();

        $this->assertEquals(1.5, $product->refresh()->weight_value);
    }

    private function admin(): User
    {
        $this->configureShopperCpanel();
        $admin = User::factory()->create();
        $admin->assignRole(config('shopper.admin.roles.admin'));

        return $admin;
    }
}
