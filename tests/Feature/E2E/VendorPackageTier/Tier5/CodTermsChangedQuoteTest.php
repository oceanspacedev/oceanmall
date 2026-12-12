<?php

declare(strict_types=1);

namespace Tests\Feature\E2E\VendorPackageTier\Tier5;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Shopper\Core\Models\Order;
use Tests\Feature\E2E\VendorPackageTier\Support\KomerceHttpFakeBuilder;
use Tests\Feature\E2E\VendorPackageTier\Support\VendorPackageTierTestCase;

/**
 * The courier quoted the same service at the same price, but no longer
 * collects cash on delivery: a COD order on the old quote would ship a parcel
 * nobody collects for.
 */
final class CodTermsChangedQuoteTest extends VendorPackageTierTestCase
{
    public function test_a_courier_that_stopped_offering_cod_is_picked_again_before_a_cod_order(): void
    {
        $product = $this->fixtures->createStockedProduct(100000, 20, 500);
        $cod = true;
        $this->applyTier('komship')->withRoute(
            KomerceHttpFakeBuilder::DELIVERY_BASE.'/tariff/api/v1/calculate*',
            static function (Request $request) use (&$cod) {
                return Http::response([
                    'meta' => ['code' => 200, 'status' => 'success'],
                    'data' => ['calculate_reguler' => [[
                        'shipping_name' => 'JNE', 'service_name' => 'JNEFlat', 'weight' => 1, 'is_cod' => $cod,
                        'shipping_cost' => 12000, 'shipping_cashback' => 0, 'shipping_cost_net' => 12000,
                        'grandtotal' => 112000, 'service_fee' => 0, 'etd' => '1-2 day',
                    ]], 'calculate_cargo' => [], 'calculate_instant' => []],
                ]);
            }
        )->apply();

        $user = $this->apiCustomerWithCart($product);
        $this->apiSaveShippingAddress($user)->assertOk();
        $this->apiPickShippingOption($user, 'jne:JNEFlat')->assertOk();

        $cod = false;
        $this->travel(11)->minutes();

        $this->apiLoadCheckout($user)
            ->assertOk()
            ->assertJsonPath('data.shipping_rates.0.is_cod', false)
            ->assertJsonPath('data.shipping_option', null);

        $this->apiAs($user)->postJson('/api/v1/checkout/place-order', [
            'payment_method_id' => $this->fixtures->paymentMethods['cod']->id,
            'expected_total' => 112000,
        ])->assertUnprocessable();

        // Picked again on today's terms, COD is refused for it.
        $this->apiPickShippingOption($user, 'jne:JNEFlat')->assertOk();
        $this->apiAs($user)->postJson('/api/v1/checkout/place-order', [
            'payment_method_id' => $this->fixtures->paymentMethods['cod']->id,
            'expected_total' => 112000,
        ])->assertUnprocessable()
            ->assertJsonPath('message', 'Kurir yang dipilih tidak mendukung Cash on Delivery (COD). Pilih kurir atau metode pembayaran lain.');

        $this->assertSame(0, Order::query()->count());
    }
}
