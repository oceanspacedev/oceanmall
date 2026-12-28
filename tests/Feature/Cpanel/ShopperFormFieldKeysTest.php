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
use Shopper\Core\Enum\CollectionType;
use Shopper\Core\Models\Collection;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\ProductVariant;
use Shopper\Core\Models\Setting;
use Spatie\Permission\Models\Role;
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

    /** LIKE alone tells "kabel" from "Kabel" on PostgreSQL, and reads "%" as anything. */
    public function test_the_discount_form_searches_whatever_the_case_and_takes_the_text_literally(): void
    {
        $role = config('shopper.admin.roles.user');
        Role::query()->firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        $customer = User::factory()->create(['first_name' => 'Siti', 'last_name' => 'Aminah', 'email' => 'siti@example.com']);
        $customer->assignRole($role);
        $form = $this->open('shopper-slide-overs.discount-form')
            ->assertSee('Nilai potongan')
            ->set('data.apply_to', 'products')
            ->set('data.eligibility', 'customers');
        $found = fn (string $field, string $search): array => array_column(
            $form->instance()->callSchemaComponentMethod($this->keyOf($form, $field), 'getSearchResultsForJs', ['search' => $search]) ?? [],
            'label',
        );

        $this->assertSame(['Kabel Data Merah'], $found('products', 'kABEL data'));
        $this->assertSame([], $found('products', '%'));
        $this->assertSame([$customer->full_name], $found('customers', 'AMINAH'));
        $this->assertSame([$customer->full_name], $found('customers', 'SITI@example'));
        $this->assertSame([], $found('customers', '_'));
    }

    public function test_a_new_variant_with_a_price_of_zero_is_refused_in_its_field(): void
    {
        $idr = Currency::query()->where('code', 'IDR')->value('id');
        $form = $this->open('shopper-slide-overs.add-variant', ['product' => $this->product])
            ->set('data.name', 'Merah')
            ->set("data.prices.{$idr}.amount", '0')
            ->call('save')
            ->assertHasErrors(["data.prices.{$idr}.amount" => 'gt']);
        $this->assertSame(0, ProductVariant::query()->count());

        $form->set("data.prices.{$idr}.amount", '25.000')->call('save')->assertHasNoErrors();
        $this->assertSame(25000, ProductVariant::query()->sole()->prices()->sole()->amount);
    }

    #[DataProvider('tightenedForms')]
    public function test_the_server_finds_every_field_by_the_key_on_the_page(string $component, string $needs): void
    {
        $form = $this->open($component, match ($needs) {
            'product' => ['product' => $this->product],
            'variant' => ['product' => $this->product, 'variant' => ProductVariant::factory()->create(['product_id' => $this->product->id])],
            'collection' => ['collection' => Collection::factory()->create(['type' => CollectionType::Auto])],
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
            'collection conditions' => ['shopper-slide-overs.collection-rules', 'collection'],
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
