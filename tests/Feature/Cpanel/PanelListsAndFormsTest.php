<?php

declare(strict_types=1);

namespace Tests\Feature\Cpanel;

use App\Livewire\Shopper\Collections\CollectionProducts;
use App\Livewire\Shopper\InitializationWizard;
use App\Livewire\Shopper\Pages\AbandonedCarts;
use App\Livewire\Shopper\Pages\CustomerCreate;
use App\Livewire\Shopper\Pages\CustomerShow;
use App\Livewire\Shopper\Pages\ManualPaymentProofs;
use App\Livewire\Shopper\Pages\ReviewIndex;
use App\Livewire\Shopper\Pages\Settings\Carriers;
use App\Livewire\Shopper\Pages\Settings\TeamIndex;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Support\StaffErrorText;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Enum\CollectionType;
use Shopper\Core\Enum\Operator;
use Shopper\Core\Enum\ProductType;
use Shopper\Core\Enum\Rule;
use Shopper\Core\Models\Carrier;
use Shopper\Core\Models\Collection;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Review;
use Shopper\Core\Models\Setting;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Shopper's lists and forms as staff use them: what a search finds, what a save keeps, what a page says. */
final class PanelListsAndFormsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureShopperCpanel();
        $this->sellInRupiah();
        $this->admin = User::factory()->create();
        $this->admin->assignRole(Role::query()->firstOrCreate(['name' => config('shopper.admin.roles.admin'), 'guard_name' => 'web']));
        $this->actingAs($this->admin);
    }

    public function test_reviews_are_found_and_sorted_by_customer_and_product(): void
    {
        $byBudi = $this->review('Budi', 'Kabel Data');
        $bySiti = $this->review('Siti', 'Adaptor');

        Livewire::test(ReviewIndex::class)
            ->searchTable('budi')->assertCanSeeTableRecords([$byBudi])->assertCanNotSeeTableRecords([$bySiti])
            ->searchTable('adaptor')->assertCanSeeTableRecords([$bySiti])->assertCanNotSeeTableRecords([$byBudi])
            ->searchTable('zzzz')->assertCanNotSeeTableRecords([$byBudi, $bySiti])
            ->searchTable()
            ->sortTable('author.full_name')->assertCanSeeTableRecords([$byBudi, $bySiti], inOrder: true)
            ->sortTable('reviewrateable.name')->assertCanSeeTableRecords([$bySiti, $byBudi], inOrder: true);
    }

    public function test_the_review_button_says_what_it_does(): void
    {
        $review = $this->review('Budi', 'Kabel Data');

        Livewire::test('shopper-slide-overs.review-detail', ['review' => $review])
            ->assertSee('Setujui dan tampilkan')
            ->callAction('approved')
            ->assertNotified('Ulasan tampil di toko');

        $this->assertTrue((bool) $review->refresh()->approved);
        Livewire::test('shopper-slide-overs.review-detail', ['review' => $review])->assertSee('Sembunyikan dari toko');
    }

    public function test_a_category_is_never_put_under_itself(): void
    {
        $audio = Category::factory()->create(['name' => 'Audio', 'slug' => 'audio', 'is_enabled' => true]);
        $earphone = Category::factory()->create(['name' => 'Earphone', 'is_enabled' => true, 'parent_id' => $audio->id]);
        $charger = Category::factory()->create(['name' => 'Charger', 'is_enabled' => true]);

        foreach ([$audio, $earphone] as $parent) {
            Livewire::test('shopper-slide-overs.category-form', ['category' => $audio])
                ->set('data.parent_id', $parent->id)
                ->call('save')
                ->assertHasErrors('data.parent_id');
        }

        Livewire::test('shopper-slide-overs.category-form', ['category' => $audio])
            ->set('data.parent_id', $charger->id)
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame($charger->id, (int) $audio->refresh()->parent_id);
    }

    public function test_a_collection_condition_without_a_value_is_refused_in_its_field(): void
    {
        $collection = Collection::factory()->create(['type' => CollectionType::Auto]);

        Livewire::test('shopper-slide-overs.collection-rules', ['collection' => $collection])
            ->set('data.rules', ['baru' => ['rule' => Rule::ProductCreatedAt->value, 'operator' => Operator::GreaterThan->value, 'date_value' => null]])
            ->call('store')
            ->assertHasErrors('data.rules.baru.date_value');
    }

    public function test_the_products_of_a_collection_show_their_type_in_words(): void
    {
        $collection = Collection::factory()->create(['type' => CollectionType::Manual]);
        $collection->products()->attach(Product::factory()->create(['name' => 'Kabel Data', 'type' => ProductType::Variant]));

        $this->get(route('shopper.collections.edit', $collection))
            ->assertOk()
            ->assertSeeLivewire(CollectionProducts::class);
        Livewire::test(CollectionProducts::class, ['collection' => $collection])
            ->assertTableColumnFormattedStateSet('type', ProductType::Variant->getLabel(), $collection->products()->first());
    }

    public function test_the_setup_leaves_the_warehouse_alone_and_stores_nothing_before_the_end(): void
    {
        $warehouse = Inventory::factory()->create(['name' => 'Gudang Cirebon', 'is_default' => true]);
        Setting::query()->whereIn('key', ['email', 'street_address'])->delete();
        $country = Country::query()->first() ?? Country::factory()->create();

        $wizard = Livewire::test(InitializationWizard::class)
            ->set('data.name', 'OceanMall')
            ->set('data.email', 'toko@example.com')
            ->set('data.country_id', $country->id);
        $this->assertNull(Setting::query()->where('key', 'email')->value('value'));

        $wizard->set('data.street_address', 'Jl. Contoh 1')
            ->set('data.city', 'Cirebon')
            ->set('data.state', 'Jawa Barat')
            ->set('data.postal_code', '45153')
            ->set('data.phone_number', '081234567890')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('toko@example.com', Setting::query()->where('key', 'email')->value('value'));
        $this->assertSame(1, Inventory::query()->count());
        $this->assertSame('Gudang Cirebon', $warehouse->refresh()->name);
    }

    public function test_abandoned_carts_are_filtered_by_customer_and_whole_days(): void
    {
        $buyer = User::factory()->create(['first_name' => 'Budi']);
        $mine = $this->abandonedCart($buyer, '2026-12-10 20:00:00');
        $older = $this->abandonedCart(User::factory()->create(), '2026-12-08 09:00:00');

        Livewire::test(AbandonedCarts::class)
            ->filterTable('customer_id', $buyer->id)->assertCanSeeTableRecords([$mine])->assertCanNotSeeTableRecords([$older])
            ->resetTableFilters()
            ->filterTable('created_at', ['from' => '2026-12-09', 'to' => '2026-12-10'])
            ->assertCanSeeTableRecords([$mine])->assertCanNotSeeTableRecords([$older]);

        $shopping = User::factory()->create();
        Cart::query()->whereKey($this->abandonedCart($shopping, '2026-12-10 09:00:00')->id)->update(['updated_at' => now()]);
        $offered = Livewire::test(AbandonedCarts::class)->instance()->getTable()->getFilter('customer_id')->getOptions();
        $this->assertArrayHasKey($buyer->id, $offered);
        $this->assertArrayNotHasKey($shopping->id, $offered);
    }

    public function test_editing_a_courier_keeps_its_nested_settings(): void
    {
        $carrier = Carrier::factory()->create(['driver' => 'manual', 'metadata' => ['courier_code' => 'jne', 'services' => ['REG', 'YES']]]);

        Livewire::test(Carriers::class)->callTableAction('edit', $carrier, data: ['name' => 'JNE Baru'])->assertHasNoTableActionErrors();

        $metadata = $carrier->refresh()->metadata;
        $this->assertSame('JNE Baru', $carrier->name);
        $this->assertSame(['REG', 'YES'], $metadata['services']);
        $this->assertSame('jne', $metadata['courier_code']);
    }

    public function test_a_courier_key_cannot_replace_the_settings_its_provider_keeps(): void
    {
        $carrier = Carrier::factory()->create(['driver' => 'manual', 'metadata' => ['courier_code' => 'jne', 'services' => ['REG', 'YES']]]);

        Livewire::test(Carriers::class)
            ->callTableAction('edit', $carrier, data: ['metadata' => [['key' => 'courier_code', 'value' => 'jne'], ['key' => 'services', 'value' => 'REG']]])
            ->assertHasTableActionErrors(['metadata']);

        $this->assertSame(['REG', 'YES'], $carrier->refresh()->metadata['services']);
    }

    public function test_a_review_decided_by_a_colleague_meanwhile_is_not_turned_around(): void
    {
        $review = $this->review('Budi', 'Kabel Data');
        $review->update(['approved' => false]);
        $panel = Livewire::test('shopper-slide-overs.review-detail', ['review' => $review])->assertSee('Setujui dan tampilkan');

        $review->update(['approved' => true]);
        $panel->callAction('approved');

        $this->assertTrue((bool) $review->refresh()->approved);
    }

    public function test_an_anonymised_customer_offers_no_action(): void
    {
        $customer = User::factory()->create(['email' => 'pelanggan-7@anonymized.local']);
        $customer->assignRole(Role::query()->firstOrCreate(['name' => config('shopper.admin.roles.user'), 'guard_name' => 'web']));

        Livewire::test(CustomerShow::class, ['user' => $customer->id])
            ->assertSee('Dianonimkan')
            ->assertDontSee('Tangguhkan')
            ->assertDontSee('Anonimkan pelanggan');
    }

    public function test_a_generated_password_fills_both_fields(): void
    {
        $form = Livewire::test(CustomerCreate::class)
            ->callAction(TestAction::make(__('shopper::words.generate'))->schemaComponent('password'));

        $this->assertSame(12, mb_strlen((string) $form->get('data.password')));
        $this->assertSame($form->get('data.password'), $form->get('data.password_confirmation'));
        $this->assertFalse(Hash::isHashed((string) $form->get('data.password')));
    }

    public function test_a_new_team_member_is_in_the_list_without_a_reload(): void
    {
        $page = Livewire::test(TeamIndex::class);
        $staff = User::factory()->create(['email' => 'kasir@example.com']);
        $staff->assignRole(config('shopper.admin.roles.admin'));

        $page->assertDontSee('kasir@example.com')->dispatch('teamUpdate')->assertSee('kasir@example.com');
    }

    public function test_a_search_without_a_match_is_not_an_empty_list(): void
    {
        Livewire::test(ManualPaymentProofs::class)
            ->assertDontSee(__('filament-tables::table.empty.heading'))
            ->searchTable('zzzz')
            ->assertSee(__('filament-tables::table.empty.heading'));
    }

    public function test_addresses_without_a_page_answer_in_the_panel(): void
    {
        $this->get('/cpanel/setting/analytics')->assertOk();
        $this->get('/cpanel/tidak-ada')->assertNotFound()->assertSee('Kembali ke dasbor');
        $this->get('/tidak-ada')->assertNotFound()->assertDontSee('Kembali ke dasbor');
    }

    public function test_unlabelled_filters_and_columns_are_named_in_indonesian(): void
    {
        $this->get(route('shopper.discounts.index'))->assertOk()->assertDontSee('Is active')->assertDontSee('Eligibility');
        Category::factory()->create();
        $this->get(route('shopper.categories.index'))->assertOk()->assertDontSee('Is enabled')->assertSee('Diaktifkan');
    }

    public function test_a_provider_that_cannot_be_reached_is_said_in_words(): void
    {
        $down = 'Server penyedia tidak bisa dihubungi. Coba lagi beberapa menit lagi.';

        $this->assertSame($down, StaffErrorText::provider('API error from [komerce]: cURL error 28: Operation timed out after 30001 milliseconds (see https://curl.haxx.se) for https://delivery.example.invalid/order'));
        $this->assertSame($down, StaffErrorText::provider('cURL error 6: Could not resolve host: delivery.example.invalid'));
        $this->assertSame('Saldo tidak cukup', StaffErrorText::provider('API error from [komerce]: Saldo tidak cukup'));
        $this->assertSame('Pickup sudah diajukan.', StaffErrorText::provider('Pickup sudah diajukan.'));
    }

    private function review(string $customer, string $product): Review
    {
        return Review::query()->create([
            'reviewrateable_id' => Product::factory()->create(['name' => $product])->id,
            'reviewrateable_type' => (new Product)->getMorphClass(),
            'author_id' => User::factory()->create(['first_name' => $customer, 'last_name' => 'Uji'])->id,
            'author_type' => (new User)->getMorphClass(),
            'rating' => 4,
            'title' => 'Bagus',
            'content' => 'Sesuai foto',
            'approved' => false,
        ])->refresh();
    }

    private function abandonedCart(User $buyer, string $createdAt): Cart
    {
        $cart = Cart::query()->create(['customer_id' => $buyer->id, 'currency_code' => 'IDR']);
        $product = Product::factory()->create();
        $cart->lines()->create(['purchasable_type' => $product->getMorphClass(), 'purchasable_id' => $product->id, 'quantity' => 1, 'unit_price_amount' => 10000]);
        Cart::query()->whereKey($cart->id)->update(['created_at' => $createdAt, 'updated_at' => now()->subDays(3)]);

        return $cart->refresh();
    }
}
