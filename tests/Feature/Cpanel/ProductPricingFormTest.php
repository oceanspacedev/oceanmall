<?php

declare(strict_types=1);

namespace Tests\Feature\Cpanel;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Price;
use Shopper\Core\Models\Setting;
use Tests\TestCase;

/**
 * The cpanel price form reads rupiah the Indonesian way, refuses what it
 * cannot save, and says "updated" only when it saved.
 */
final class ProductPricingFormTest extends TestCase
{
    use RefreshDatabase;

    private Currency $idr;

    private Currency $usd;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureShopperCpanel();
        $this->idr = $this->sellInRupiah();
        $this->usd = Currency::query()->where('code', 'USD')->first()
            ?? Currency::factory()->create(['code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'format' => '$1,234.56']);
        Setting::query()->updateOrCreate(['key' => 'currencies'], ['value' => [$this->idr->id, $this->usd->id]]);
        Cache::forget('shopper-setting.currencies');
        $this->product = Product::factory()->create();
    }

    public function test_149_000_written_the_indonesian_way_is_saved_as_rp_149_000(): void
    {
        $this->pricing($this->idr)
            ->set("data.{$this->idr->id}.amount", '149.000')
            ->call('save')
            ->assertHasNoErrors()
            ->assertNotified('Harga produk Anda telah diperbarui!');

        $this->assertSame(149000, $this->priceIn($this->idr)?->amount);
    }

    public function test_a_rupiah_field_is_masked_with_thousand_dots_and_keeps_a_typed_comma(): void
    {
        $this->pricing($this->idr)->assertSeeHtml("\$money(\$input, ',', '.', 2)");
        $this->pricing($this->usd)->assertSeeHtml("\$money(\$input, '.', ',', 2)");
    }

    /** The field sends "150.000,00" as 150000.00: no dots between thousands, a dot for the comma. */
    #[TestWith(['150000.00'])]
    #[TestWith(['12.34'])]
    #[TestWith(['150.000,00'])]
    public function test_a_rupiah_amount_with_a_comma_is_refused_and_the_old_price_stays(string $typed): void
    {
        $this->priced($this->idr, 90000);

        $this->pricing($this->idr)
            ->set("data.{$this->idr->id}.amount", $typed)
            ->call('save')
            ->assertHasErrors(["data.{$this->idr->id}.amount"]);

        $this->assertSame(90000, $this->priceIn($this->idr)?->amount);
    }

    public function test_dollars_keep_two_decimals(): void
    {
        $this->pricing($this->usd)
            ->set("data.{$this->usd->id}.amount", '12.50')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(1250, $this->priceIn($this->usd)?->amount);
    }

    public function test_a_price_of_zero_is_refused_and_the_old_price_stays(): void
    {
        $this->priced($this->idr, 150000);

        $this->pricing($this->idr)
            ->set("data.{$this->idr->id}.amount", '0')
            ->call('save')
            ->assertHasErrors(["data.{$this->idr->id}.amount" => 'gt'])
            ->assertNotNotified('Harga produk Anda telah diperbarui!');

        $this->assertSame(150000, $this->priceIn($this->idr)?->amount);
    }

    public function test_emptying_a_saved_price_is_refused_and_the_old_price_stays(): void
    {
        $this->priced($this->idr, 150000);

        $this->pricing($this->idr)
            ->set("data.{$this->idr->id}.amount", '')
            ->call('save')
            ->assertHasErrors(["data.{$this->idr->id}.amount" => 'required'])
            ->assertNotNotified('Harga produk Anda telah diperbarui!');

        $this->assertSame(150000, $this->priceIn($this->idr)?->amount);
    }

    public function test_text_is_refused_in_its_field(): void
    {
        $this->priced($this->idr, 150000);

        $this->pricing($this->idr)
            ->set("data.{$this->idr->id}.amount", 'abc')
            ->call('save')
            ->assertHasErrors(["data.{$this->idr->id}.amount" => 'numeric'])
            ->assertNotNotified('Harga produk Anda telah diperbarui!');

        $this->assertSame(150000, $this->priceIn($this->idr)?->amount);
    }

    public function test_a_currency_left_empty_when_adding_prices_is_simply_not_sold(): void
    {
        $this->pricing()
            ->set("data.{$this->idr->id}.amount", '149.000')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(149000, $this->priceIn($this->idr)?->amount);
        $this->assertNull($this->priceIn($this->usd));
    }

    public function test_adding_prices_with_every_field_empty_is_refused(): void
    {
        $this->pricing()
            ->call('save')
            ->assertHasErrors(["data.{$this->idr->id}.amount"])
            ->assertNotNotified('Harga produk Anda telah diperbarui!');

        $this->assertSame(0, Price::query()->count());
    }

    private function pricing(?Currency $currency = null): Testable
    {
        $admin = User::factory()->create();
        $admin->assignRole(config('shopper.admin.roles.admin'));

        return Livewire::actingAs($admin)->test('shopper-slide-overs.manage-pricing', [
            'modelId' => $this->product->id,
            'modelType' => Product::class,
            'currencyId' => $currency?->id,
        ]);
    }

    private function priced(Currency $currency, int $amount): void
    {
        Price::query()->create([
            'priceable_type' => $this->product->getMorphClass(),
            'priceable_id' => $this->product->id,
            'currency_id' => $currency->id,
            'amount' => $amount,
        ]);
    }

    private function priceIn(Currency $currency): ?Price
    {
        return Price::query()
            ->where('priceable_type', $this->product->getMorphClass())
            ->where('priceable_id', $this->product->id)
            ->where('currency_id', $currency->id)
            ->first();
    }
}
