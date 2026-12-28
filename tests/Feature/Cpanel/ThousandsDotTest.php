<?php

declare(strict_types=1);

namespace Tests\Feature\Cpanel;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Core\Enum\CollectionType;
use Shopper\Core\Enum\Operator;
use Shopper\Core\Enum\Rule;
use Shopper\Core\Models\Collection;
use Shopper\Core\Models\CollectionRule;
use Shopper\Core\Models\ProductVariant;
use Tests\TestCase;

/** "200.000" is two hundred thousand and "1.500" gram is a kilogram and a half, in every number field staff type in. */
final class ThousandsDotTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureShopperCpanel();
        $this->sellInRupiah();
        $this->admin = User::factory()->create();
        $this->admin->assignRole(config('shopper.admin.roles.admin'));
    }

    #[DataProvider('readableConditions')]
    public function test_a_collection_condition_is_read_the_indonesian_way(Rule $rule, string $typed, string $stored): void
    {
        $condition = $this->condition($rule);

        $this->saveCondition($condition, $typed)->assertHasNoErrors();

        $this->assertSame($stored, (string) $condition->refresh()->value);
    }

    /** @return array<string, array{Rule, string, string}> */
    public static function readableConditions(): array
    {
        return [
            'price' => [Rule::ProductPrice, '200.000', '200000'],
            'price in millions' => [Rule::ProductPrice, '1.500.000', '1500000'],
            'price without dots' => [Rule::ProductPrice, '200000', '200000'],
            'price before the discount' => [Rule::CompareAtPrice, '99.000', '99000'],
            'stock' => [Rule::InventoryStock, '1.000', '1000'],
            'sales' => [Rule::ProductSalesCount, '5', '5'],
            'rating keeps its decimal' => [Rule::ProductRating, '4.5', '4.5'],
        ];
    }

    #[DataProvider('unreadableConditions')]
    public function test_a_condition_that_cannot_be_read_is_refused_and_the_old_one_stays(Rule $rule, string $typed): void
    {
        $condition = $this->condition($rule);

        $this->saveCondition($condition, $typed)->assertHasErrors(["data.rules.record-{$condition->id}.value"]);

        $this->assertSame('5', (string) $condition->refresh()->value);
    }

    /** @return array<string, array{Rule, string}> */
    public static function unreadableConditions(): array
    {
        return [
            'price with cents' => [Rule::ProductPrice, '100.00'],
            'price with a comma' => [Rule::ProductPrice, '200,000'],
            'price below zero' => [Rule::ProductPrice, '-5000'],
            'half a piece in stock' => [Rule::InventoryStock, '2.5'],
        ];
    }

    #[DataProvider('weights')]
    public function test_a_weight_in_grams_is_read_the_indonesian_way(string $typed, string $unit, float $stored): void
    {
        $product = Product::factory()->create();
        $variant = ProductVariant::factory()->create(['product_id' => $product->id]);

        Livewire::actingAs($this->admin)
            ->test('shopper-products.form.shipping', ['product' => $product])
            ->set('data.weight_unit', $unit)
            ->set('data.weight_value', $typed)
            ->call('store')
            ->assertHasNoErrors();
        Livewire::actingAs($this->admin)
            ->test('shopper-slide-overs.update-variant', ['product' => $product, 'variant' => $variant])
            ->set('data.weight_unit', $unit)
            ->set('data.weight_value', $typed)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame($stored, (float) $product->refresh()->weight_value);
        $this->assertSame($stored, (float) $variant->refresh()->weight_value);
    }

    /** @return array<string, array{string, string, float}> */
    public static function weights(): array
    {
        return [
            'a kilogram and a half in grams' => ['1.500', 'g', 1500.0],
            'grams without a dot' => ['250', 'g', 250.0],
            'grams as saved' => ['1500.00', 'g', 1500.0],
            'less than a gram' => ['0.500', 'g', 0.5],
            'kilograms keep their decimals' => ['1.500', 'kg', 1.5],
        ];
    }

    private function condition(Rule $rule): CollectionRule
    {
        return CollectionRule::query()->create([
            'collection_id' => Collection::factory()->create(['type' => CollectionType::Auto])->id,
            'rule' => $rule,
            'operator' => Operator::LessThan,
            'value' => '5',
        ]);
    }

    private function saveCondition(CollectionRule $condition, string $typed): Testable
    {
        return Livewire::actingAs($this->admin)
            ->test('shopper-slide-overs.collection-rules', ['collection' => $condition->collection])
            ->set("data.rules.record-{$condition->id}.value", $typed)
            ->call('store');
    }
}
