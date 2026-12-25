<?php

declare(strict_types=1);

namespace Tests\Feature\Cpanel;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Core\Models\ProductVariant;
use Shopper\Core\Models\Setting;
use Tests\TestCase;

/**
 * The browser asks the server about a field by the key the page gave it. The
 * forms we tighten (SchemaFields) must hand out the keys the server knows, or a
 * select finds no option and an upload no file.
 */
final class ShopperFormFieldKeysTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureShopperCpanel();
        $idr = $this->sellInRupiah();
        Setting::query()->updateOrCreate(['key' => 'currencies'], ['value' => [$idr->id]]);
        Cache::forget('shopper-setting.currencies');
        $this->product = Product::factory()->create(['name' => 'Kabel Data Merah', 'is_visible' => true, 'published_at' => now()->subDay()]);
    }

    public function test_staff_find_a_product_by_name_in_the_discount_form(): void
    {
        $form = $this->open('shopper-slide-overs.discount-form')->set('data.apply_to', 'products');
        $key = $this->keyOf($form, 'products');

        $options = $form->instance()->callSchemaComponentMethod($key, 'getSearchResultsForJs', ['search' => 'Kabel']);

        $this->assertSame(['Kabel Data Merah'], array_column($options ?? [], 'label'));
    }

    #[DataProvider('tightenedForms')]
    public function test_the_server_finds_every_field_by_the_key_on_the_page(string $component, string $needs): void
    {
        $form = $this->open($component, match ($needs) {
            'product' => ['product' => $this->product],
            'variant' => ['product' => $this->product, 'variant' => ProductVariant::factory()->create(['product_id' => $this->product->id])],
            'model' => ['modelId' => $this->product->id, 'modelType' => Product::class],
            default => [],
        });
        $fields = $form->instance()->getSchema('form')->getFlatFields(withHidden: true);

        $this->assertNotEmpty($fields);
        foreach ($fields as $field) {
            $this->assertStringStartsWith('form.', (string) $field->getKey());
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function tightenedForms(): array
    {
        return [
            'discount' => ['shopper-slide-overs.discount-form', ''],
            'team member' => ['shopper-slide-overs.create-team-member', ''],
            'new product' => ['shopper-slide-overs.add-product', ''],
            'new variant' => ['shopper-slide-overs.add-variant', 'product'],
            'variant' => ['shopper-slide-overs.update-variant', 'variant'],
            'prices' => ['shopper-slide-overs.manage-pricing', 'model'],
            'product stock' => ['shopper-products.form.inventory', 'product'],
            'product shipping' => ['shopper-products.form.shipping', 'product'],
        ];
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private function open(string $component, array $parameters = []): Testable
    {
        $admin = User::factory()->create();
        $admin->assignRole(config('shopper.admin.roles.admin'));

        return Livewire::actingAs($admin)->test($component, $parameters);
    }

    private function keyOf(Testable $form, string $name): string
    {
        foreach ($form->instance()->getSchema('form')->getFlatFields(withHidden: true) as $field) {
            if ($field->getName() === $name) {
                return (string) $field->getKey();
            }
        }

        $this->fail("No field named {$name}.");
    }
}
