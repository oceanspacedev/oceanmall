<?php

declare(strict_types=1);

namespace Tests\Feature\Cpanel;

use App\Actions\Checkout\FetchDeliveryRates;
use App\Actions\Warehouse\OverrideAllocation;
use App\Livewire\Shopper\OrderAllocationOverride;
use App\Livewire\Shopper\Pages\AllocationOverrideLogs;
use App\Models\AllocationOverrideLog;
use App\Models\OrderShipment;
use App\Models\OrderShipmentLine;
use App\Models\Product;
use App\Models\User;
use App\Shipping\ShipmentMetadata;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderAddress;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class OverrideAllocationTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_move_allocation_before_awb_and_recalculate_rates(): void
    {
        $fixture = $this->shipmentFixture();
        $rates = $this->fakeRates([
            $fixture['fromInventory']->id => [
                $this->rate('jne', 'REG', 11000),
                $this->rate('sicepat', 'BEST', 9000),
            ],
            $fixture['toInventory']->id => [
                $this->rate('jnt', 'EZ', 15000),
                $this->rate('jne', 'YES', 20000),
            ],
        ]);
        $this->app->instance(FetchDeliveryRates::class, $rates);

        // Stock was already decreased at source for the order; destination still holds stock.
        $fixture['product']->decreaseStock($fixture['fromInventory']->id, 2);

        resolve(OverrideAllocation::class)->handle($fixture['order'], [[
            'shipment_line_id' => $fixture['sourceLine']->id,
            'purchasable_type' => $fixture['product']->getMorphClass(),
            'purchasable_id' => $fixture['product']->id,
            'qty' => 1,
            'from_inventory_id' => $fixture['fromInventory']->id,
            'to_inventory_id' => $fixture['toInventory']->id,
        ]], $fixture['actor']);

        $sourceLine = $fixture['sourceLine']->refresh();
        $targetLine = OrderShipmentLine::query()
            ->where('order_shipment_id', $fixture['targetShipment']->id)
            ->where('purchasable_type', $fixture['product']->getMorphClass())
            ->where('purchasable_id', $fixture['product']->id)
            ->firstOrFail();

        $this->assertSame(1, $sourceLine->qty);
        $this->assertSame(2, $targetLine->qty);
        $this->assertSame(226000, $fixture['order']->refresh()->price_amount);
        $this->assertSame([[$fixture['fromInventory']->id, 1], [$fixture['toInventory']->id, 2]], $rates->calls);
        $this->assertSame('jne', $fixture['sourceShipment']->refresh()->carrier_code);
        $this->assertSame('REG', $fixture['sourceShipment']->service_code);
        $this->assertSame(11000, $fixture['sourceShipment']->cost);
        $this->assertSame('jnt', $fixture['targetShipment']->refresh()->carrier_code);
        $this->assertSame('EZ', $fixture['targetShipment']->service_code);
        $this->assertSame(15000, $fixture['targetShipment']->cost);
        $this->assertDatabaseHas('allocation_override_logs', [
            'order_id' => $fixture['order']->id,
            'user_id' => $fixture['actor']->id,
            'from_inventory_id' => $fixture['fromInventory']->id,
            'to_inventory_id' => $fixture['toInventory']->id,
        ]);

        // Source restored +1 (3), destination debited -1 (4 if started at 5)
        $this->assertSame(4, $fixture['product']->fresh()->stockInventory($fixture['fromInventory']->id));
        $this->assertSame(4, $fixture['product']->fresh()->stockInventory($fixture['toInventory']->id));
    }

    public function test_a_new_parcel_keeps_the_courier_the_buyer_picked_when_the_new_warehouse_offers_it(): void
    {
        $fixture = $this->shipmentFixture();
        $fixture['targetShipment']->lines()->delete();
        $fixture['targetShipment']->delete();
        $this->app->instance(FetchDeliveryRates::class, $this->fakeRates([
            $fixture['fromInventory']->id => [$this->rate('jne', 'REG', 12000)],
            $fixture['toInventory']->id => [
                $this->rate('sicepat', 'BEST', 9000),
                $this->rate('jne', 'REG', 15000),
            ],
        ]));
        $fixture['product']->decreaseStock($fixture['fromInventory']->id, 2);

        resolve(OverrideAllocation::class)->handle($fixture['order'], [[
            'shipment_line_id' => $fixture['sourceLine']->id,
            'qty' => 1,
            'from_inventory_id' => $fixture['fromInventory']->id,
            'to_inventory_id' => $fixture['toInventory']->id,
        ]], $fixture['actor']);

        $parcel = OrderShipment::query()->where('order_id', $fixture['order']->id)->where('inventory_id', $fixture['toInventory']->id)->sole();
        $this->assertSame(['jne', 'REG', 15000], [$parcel->carrier_code, $parcel->service_code, $parcel->cost]);
        $this->assertSame([], AllocationOverrideLog::query()->where('order_id', $fixture['order']->id)->sole()->courierChanges());
    }

    public function test_staff_read_which_courier_replaced_the_buyers_when_the_new_warehouse_does_not_offer_it(): void
    {
        $fixture = $this->shipmentFixture();
        $fixture['targetShipment']->lines()->delete();
        $fixture['targetShipment']->delete();
        $fixture['toInventory']->update(['name' => 'Gudang Bandung']);
        $this->app->instance(FetchDeliveryRates::class, $this->fakeRates([
            $fixture['fromInventory']->id => [$this->rate('jne', 'REG', 12000)],
            $fixture['toInventory']->id => [
                [...$this->rate('sicepat', 'BEST', 9000), 'carrier_name' => 'SiCepat', 'service_name' => 'BEST'],
                $this->rate('jnt', 'EZ', 15000),
            ],
        ]));
        $fixture['product']->decreaseStock($fixture['fromInventory']->id, 2);
        $admin = User::factory()->create();
        Role::query()->firstOrCreate(['name' => config('shopper.admin.roles.admin'), 'guard_name' => 'web']);
        $admin->assignRole(config('shopper.admin.roles.admin'));

        Livewire::actingAs($admin)
            ->test(OrderAllocationOverride::class, ['order' => $fixture['order']])
            ->set('shipment_line_id', $fixture['sourceLine']->id)
            ->set('qty', 1)
            ->set('from_inventory_id', $fixture['fromInventory']->id)
            ->set('to_inventory_id', $fixture['toInventory']->id)
            ->call('applyOverride')
            ->assertSet('overrideError', null)
            ->assertSet('successMessage', 'Stok berhasil dipindahkan ke gudang tujuan. Paket Gudang Bandung dikirim dengan SiCepat BEST, bukan JNE Reguler: layanan itu tidak tersedia dari gudangnya.')
            ->assertSee('Paket Gudang Bandung dikirim dengan SiCepat BEST, bukan JNE Reguler');

        $parcel = OrderShipment::query()->where('order_id', $fixture['order']->id)->where('inventory_id', $fixture['toInventory']->id)->sole();
        $this->assertSame(['sicepat', 'BEST', 9000], [$parcel->carrier_code, $parcel->service_code, $parcel->cost]);
        $this->assertSame(
            ['Paket Gudang Bandung dikirim dengan SiCepat BEST, bukan JNE Reguler'],
            AllocationOverrideLog::query()->where('order_id', $fixture['order']->id)->sole()->courierChanges(),
        );
        Livewire::actingAs($admin)
            ->test(AllocationOverrideLogs::class)
            ->assertSee('Paket Gudang Bandung dikirim dengan SiCepat BEST, bukan JNE Reguler');
    }

    public function test_recalculation_never_moves_a_shipment_to_another_provider_module(): void
    {
        $this->requireModules('Komerce', 'Biteship');

        $fixture = $this->shipmentFixture(['driver' => 'rajaongkir']);
        // Both providers quote together; Biteship's identical JNE REG is cheaper
        // and listed first. The RajaOngkir row carries a namespaced option key.
        $rates = $this->fakeRates([
            $fixture['fromInventory']->id => [
                [...$this->rate('jne', 'REG', 5000), 'driver' => 'biteship'],
                [...$this->rate('jne', 'rajaongkir|REG', 11000), 'provider_service_code' => 'REG', 'driver' => 'rajaongkir'],
            ],
            $fixture['toInventory']->id => [$this->rate('jnt', 'EZ', 15000)],
        ]);
        $this->app->instance(FetchDeliveryRates::class, $rates);
        $fixture['product']->decreaseStock($fixture['fromInventory']->id, 2);

        resolve(OverrideAllocation::class)->handle($fixture['order'], [[
            'shipment_line_id' => $fixture['sourceLine']->id,
            'purchasable_type' => $fixture['product']->getMorphClass(),
            'purchasable_id' => $fixture['product']->id,
            'qty' => 1,
            'from_inventory_id' => $fixture['fromInventory']->id,
            'to_inventory_id' => $fixture['toInventory']->id,
        ]], $fixture['actor']);

        $source = $fixture['sourceShipment']->refresh();
        $this->assertSame('rajaongkir', $source->driver);
        $this->assertSame('REG', $source->service_code);
        $this->assertSame(11000, $source->cost);
    }

    public function test_a_manual_shipment_is_still_re_quoted_by_the_stores_provider(): void
    {
        $fixture = $this->shipmentFixture(['driver' => 'manual']);
        $rates = $this->fakeRates([
            $fixture['fromInventory']->id => [[...$this->rate('jne', 'YES', 11000), 'driver' => 'acme']],
            $fixture['toInventory']->id => [$this->rate('jnt', 'EZ', 15000)],
        ]);
        $this->app->instance(FetchDeliveryRates::class, $rates);
        $fixture['product']->decreaseStock($fixture['fromInventory']->id, 2);

        resolve(OverrideAllocation::class)->handle($fixture['order'], [[
            'shipment_line_id' => $fixture['sourceLine']->id,
            'purchasable_type' => $fixture['product']->getMorphClass(),
            'purchasable_id' => $fixture['product']->id,
            'qty' => 1,
            'from_inventory_id' => $fixture['fromInventory']->id,
            'to_inventory_id' => $fixture['toInventory']->id,
        ]], $fixture['actor']);

        $this->assertSame('acme', $fixture['sourceShipment']->refresh()->driver);
        $this->assertSame(11000, $fixture['sourceShipment']->cost);
    }

    public function test_rejects_shipments_already_registered_with_komerce(): void
    {
        $fixture = $this->shipmentFixture([
            'metadata' => ['komerce' => ['order_no' => 'RO-LOCKED-1', 'order_id' => '88']],
        ]);

        $this->expectException(ValidationException::class);

        resolve(OverrideAllocation::class)->handle($fixture['order'], [[
            'shipment_line_id' => $fixture['sourceLine']->id,
            'qty' => 1,
            'from_inventory_id' => $fixture['fromInventory']->id,
            'to_inventory_id' => $fixture['toInventory']->id,
        ]]);
    }

    public function test_rejects_shipments_registered_by_any_provider_with_neutral_copy(): void
    {
        // A second provider's FulfillsShipments driver: registered (provider
        // order number), no AWB yet, still pending. No Komerce bucket at all.
        $fixture = $this->shipmentFixture([
            'driver' => 'biteship',
            'external_reference' => 'BS-ORDER-1',
        ]);

        try {
            resolve(OverrideAllocation::class)->handle($fixture['order'], [[
                'shipment_line_id' => $fixture['sourceLine']->id,
                'qty' => 1,
                'from_inventory_id' => $fixture['fromInventory']->id,
                'to_inventory_id' => $fixture['toInventory']->id,
            ]]);
            $this->fail('A provider-registered shipment must be locked.');
        } catch (ValidationException $e) {
            $message = (string) collect($e->errors())->flatten()->first();
            $this->assertStringContainsString('layanan pengiriman', $message);
            $this->assertStringNotContainsString('Komerce', $message);
        }

        $this->assertSame($fixture['fromInventory']->id, (int) $fixture['sourceLine']->fresh()->shipment->inventory_id);
    }

    /** Its booking got no answer: moved, the goods would be booked a second time. */
    #[TestWith(['sourceShipment'])]
    #[TestWith(['targetShipment'])]
    public function test_a_parcel_its_provider_may_hold_changes_once_staff_checked(string $unanswered): void
    {
        $fixture = $this->shipmentFixture(['driver' => 'komerce']);
        // A reship takes goods in and gives none away.
        $fixture['targetShipment']->forceFill(['metadata' => ['reship_of_shipment_id' => 1]])->save();
        $this->bookingUnanswered($fixture[$unanswered], '10:00');
        $checked = 'Saya sudah cek dasbor penyedia pengiriman. Paket ini tidak terdaftar di sana:';

        $form = $this->moveForm($fixture)
            ->assertSee($checked)
            ->assertSee($fixture[$unanswered]->inventory->name.', ')
            ->assertSee(', dicoba 26 Des 2026 10:00')
            ->call('applyOverride')
            ->assertSet('overrideError', 'Layanan pengiriman tidak memberi jawaban pasti saat paket ini didaftarkan, jadi paketnya mungkin sudah terdaftar. Cek dasbor penyedia dulu, lalu centang bahwa paketnya tidak ada di sana.');
        $this->assertSame(2, $fixture['sourceLine']->fresh()->qty);

        $form->set('not_booked', [$fixture[$unanswered]->id.'@2026-12-26T10:00:00+07:00'])
            ->call('applyOverride')
            ->assertSet('overrideError', null)
            ->assertSet('not_booked', [])
            ->assertDontSee($checked);
        $this->assertSame(1, $fixture['sourceLine']->fresh()->qty);
        $this->assertFalse(ShipmentMetadata::bookingUnanswered($fixture[$unanswered]->fresh()), 'What stays in it may be booked again.');
    }

    /** Staff ticked what they had looked up, and a booking got no answer after that. */
    #[TestWith(['targetShipment'])]
    #[TestWith(['sourceShipment'])]
    public function test_a_check_says_nothing_about_a_booking_tried_after_it(string $triedAfter): void
    {
        $fixture = $this->shipmentFixture(['driver' => 'komerce']);
        $this->bookingUnanswered($fixture['sourceShipment'], '10:00');
        $form = $this->moveForm($fixture)->set('not_booked', [$fixture['sourceShipment']->id.'@2026-12-26T10:00:00+07:00']);
        $this->bookingUnanswered($fixture[$triedAfter], '10:05');

        $form->call('applyOverride')->assertSee('mungkin sudah terdaftar')->assertSee(', dicoba 26 Des 2026 10:05');

        $this->assertSame(2, $fixture['sourceLine']->fresh()->qty);
        $this->assertTrue(ShipmentMetadata::bookingUnanswered($fixture['sourceShipment']->fresh()));
        $this->assertTrue(ShipmentMetadata::bookingUnanswered($fixture[$triedAfter]->fresh()));
    }

    private function bookingUnanswered(OrderShipment $shipment, string $time): void
    {
        $shipment->forceFill(['metadata' => [...(array) $shipment->metadata, 'booking_unanswered_at' => "2026-12-26T{$time}:00+07:00"]])->save();
    }

    /**
     * The move of one unit out of the source parcel, filled in and not sent.
     *
     * @param  array<string, mixed>  $fixture
     * @return Testable<OrderAllocationOverride>
     */
    private function moveForm(array $fixture): Testable
    {
        $this->app->instance(FetchDeliveryRates::class, $this->fakeRates([
            $fixture['fromInventory']->id => [$this->rate('jne', 'REG', 11000)],
            $fixture['toInventory']->id => [$this->rate('jnt', 'EZ', 15000)],
        ]));
        $admin = User::factory()->create();
        Role::query()->firstOrCreate(['name' => config('shopper.admin.roles.admin'), 'guard_name' => 'web']);
        $admin->assignRole(config('shopper.admin.roles.admin'));

        return Livewire::actingAs($admin)
            ->test(OrderAllocationOverride::class, ['order' => $fixture['order']])
            ->set('shipment_line_id', $fixture['sourceLine']->id)
            ->set('qty', 1)
            ->set('from_inventory_id', $fixture['fromInventory']->id)
            ->set('to_inventory_id', $fixture['toInventory']->id);
    }

    public function test_rejects_shipments_that_already_have_awb(): void
    {
        $fixture = $this->shipmentFixture(['awb' => 'AWB-123']);

        $this->expectException(ValidationException::class);

        resolve(OverrideAllocation::class)->handle($fixture['order'], [[
            'shipment_line_id' => $fixture['sourceLine']->id,
            'qty' => 1,
            'from_inventory_id' => $fixture['fromInventory']->id,
            'to_inventory_id' => $fixture['toInventory']->id,
        ]]);
    }

    public function test_rejects_shipments_outside_pending_or_ready_status(): void
    {
        $fixture = $this->shipmentFixture(['status' => 'labeled']);

        $this->expectException(ValidationException::class);

        resolve(OverrideAllocation::class)->handle($fixture['order'], [[
            'shipment_line_id' => $fixture['sourceLine']->id,
            'qty' => 1,
            'from_inventory_id' => $fixture['fromInventory']->id,
            'to_inventory_id' => $fixture['toInventory']->id,
        ]]);
    }

    public function test_rejects_when_destination_inventory_lacks_stock(): void
    {
        $fixture = $this->shipmentFixture(toStock: 0);

        $this->expectException(ValidationException::class);

        resolve(OverrideAllocation::class)->handle($fixture['order'], [[
            'shipment_line_id' => $fixture['sourceLine']->id,
            'qty' => 1,
            'from_inventory_id' => $fixture['fromInventory']->id,
            'to_inventory_id' => $fixture['toInventory']->id,
        ]]);
    }

    public function test_destination_stock_validation_only_requires_additional_needed_quantity(): void
    {
        $fixture = $this->shipmentFixture(toStock: 1);
        $this->app->instance(FetchDeliveryRates::class, $this->fakeRates([
            $fixture['fromInventory']->id => [$this->rate('jne', 'REG', 11000)],
            $fixture['toInventory']->id => [$this->rate('jnt', 'EZ', 15000)],
        ]));

        resolve(OverrideAllocation::class)->handle($fixture['order'], [[
            'shipment_line_id' => $fixture['sourceLine']->id,
            'qty' => 1,
            'from_inventory_id' => $fixture['fromInventory']->id,
            'to_inventory_id' => $fixture['toInventory']->id,
        ]]);

        $targetLine = OrderShipmentLine::query()
            ->where('order_shipment_id', $fixture['targetShipment']->id)
            ->where('purchasable_type', $fixture['product']->getMorphClass())
            ->where('purchasable_id', $fixture['product']->id)
            ->firstOrFail();

        $this->assertSame(2, $targetLine->qty);
    }

    public function test_recalculated_rates_receive_rajaongkir_destination_from_order_metadata(): void
    {
        $fixture = $this->shipmentFixture();
        DB::table($fixture['order']->getTable())
            ->where('id', $fixture['order']->id)
            ->update([
                'metadata' => json_encode([
                    'shipping_address' => [
                        'country_id' => 99,
                        'rajaongkir_destination_id' => '114',
                    ],
                ], JSON_THROW_ON_ERROR),
            ]);

        $rates = $this->fakeRates([
            $fixture['fromInventory']->id => [$this->rate('jne', 'REG', 11000)],
            $fixture['toInventory']->id => [$this->rate('jnt', 'EZ', 15000)],
        ]);
        $this->app->instance(FetchDeliveryRates::class, $rates);

        resolve(OverrideAllocation::class)->handle($fixture['order']->refresh(), [[
            'shipment_line_id' => $fixture['sourceLine']->id,
            'qty' => 1,
            'from_inventory_id' => $fixture['fromInventory']->id,
            'to_inventory_id' => $fixture['toInventory']->id,
        ]]);

        $this->assertNotEmpty($rates->addresses);
        foreach ($rates->addresses as $address) {
            $this->assertSame('114', $address['destination_id'] ?? null);
            $this->assertSame(99, $address['country_id'] ?? null);
        }
    }

    public function test_override_route_requires_admin_role(): void
    {
        $this->configureShopperCpanel();
        $fixture = $this->shipmentFixture();
        $this->app->instance(FetchDeliveryRates::class, $this->fakeRates([
            $fixture['fromInventory']->id => [$this->rate('jne', 'REG', 11000)],
            $fixture['toInventory']->id => [$this->rate('jnt', 'EZ', 15000)],
        ]));

        $this->actingAs(User::factory()->create())
            ->postJson(route('shopper.orders.fulfillment.override-allocation', $fixture['order']), [
                'moves' => [[
                    'shipment_line_id' => $fixture['sourceLine']->id,
                    'qty' => 1,
                    'from_inventory_id' => $fixture['fromInventory']->id,
                    'to_inventory_id' => $fixture['toInventory']->id,
                ]],
            ])
            ->assertForbidden();

        $admin = User::factory()->create();
        Role::query()->firstOrCreate(['name' => config('shopper.admin.roles.admin'), 'guard_name' => 'web']);
        $admin->assignRole(config('shopper.admin.roles.admin'));

        $this->actingAs($admin)
            ->postJson(route('shopper.orders.fulfillment.override-allocation', $fixture['order']), [
                'moves' => [[
                    'shipment_line_id' => $fixture['sourceLine']->id,
                    'qty' => 1,
                    'from_inventory_id' => $fixture['fromInventory']->id,
                    'to_inventory_id' => $fixture['toInventory']->id,
                ]],
            ])
            ->assertNoContent();
    }

    public function test_the_override_route_takes_the_bookings_staff_checked(): void
    {
        $this->configureShopperCpanel();
        $fixture = $this->shipmentFixture(['driver' => 'komerce']);
        $this->bookingUnanswered($fixture['sourceShipment'], '10:00');
        $this->moveForm($fixture);
        $route = route('shopper.orders.fulfillment.override-allocation', $fixture['order']);
        $moves = [['shipment_line_id' => $fixture['sourceLine']->id, 'qty' => 1, 'from_inventory_id' => $fixture['fromInventory']->id, 'to_inventory_id' => $fixture['toInventory']->id]];

        $this->postJson($route, ['moves' => $moves])->assertJsonValidationErrors('shipment');
        $this->postJson($route, ['moves' => $moves, 'not_booked' => [$fixture['sourceShipment']->id.'@2026-12-26T09:55:00+07:00']])->assertJsonValidationErrors('shipment');
        $this->postJson($route, ['moves' => $moves, 'not_booked' => [$fixture['sourceShipment']->id.'@2026-12-26T10:00:00+07:00']])->assertNoContent();

        $this->assertSame(1, $fixture['sourceLine']->fresh()->qty);
    }

    public function test_override_route_records_the_reason_in_the_audit_row(): void
    {
        $this->configureShopperCpanel();
        $fixture = $this->shipmentFixture();
        $this->app->instance(FetchDeliveryRates::class, $this->fakeRates([
            $fixture['fromInventory']->id => [$this->rate('jne', 'REG', 11000)],
            $fixture['toInventory']->id => [$this->rate('jnt', 'EZ', 15000)],
        ]));
        $admin = User::factory()->create();
        Role::query()->firstOrCreate(['name' => config('shopper.admin.roles.admin'), 'guard_name' => 'web']);
        $admin->assignRole(config('shopper.admin.roles.admin'));

        $this->actingAs($admin)
            ->postJson(route('shopper.orders.fulfillment.override-allocation', $fixture['order']), [
                'moves' => [[
                    'shipment_line_id' => $fixture['sourceLine']->id,
                    'qty' => 1,
                    'from_inventory_id' => $fixture['fromInventory']->id,
                    'to_inventory_id' => $fixture['toInventory']->id,
                ]],
                'reason' => '  Gudang tujuan lebih dekat  ',
            ])
            ->assertNoContent();

        $log = AllocationOverrideLog::query()->where('order_id', $fixture['order']->id)->sole();
        $this->assertSame($admin->id, $log->user_id);
        $this->assertSame('Gudang tujuan lebih dekat', $log->payload['reason'] ?? null);

        $this->actingAs($admin)
            ->postJson(route('shopper.orders.fulfillment.override-allocation', $fixture['order']), [
                'moves' => [[
                    'shipment_line_id' => $fixture['sourceLine']->id,
                    'qty' => 1,
                    'from_inventory_id' => $fixture['fromInventory']->id,
                    'to_inventory_id' => $fixture['toInventory']->id,
                ]],
                'reason' => str_repeat('x', 256),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reason');
    }

    /**
     * @param  array<string, mixed>  $sourceOverrides
     * @return array<string, mixed>
     */
    private function shipmentFixture(array $sourceOverrides = [], int $toStock = 5): array
    {
        $actor = User::factory()->create();
        $fromInventory = Inventory::factory()->create(['is_default' => true]);
        $toInventory = Inventory::factory()->create(['is_default' => false]);
        $product = Product::factory()->standard()->create();
        $product->mutateStock($fromInventory->id, 5);
        $product->mutateStock($toInventory->id, $toStock);

        $shippingAddress = OrderAddress::query()->create([
            'customer_id' => $actor->id,
            'first_name' => 'Budi',
            'last_name' => 'Santoso',
            'street_address' => 'Jl. Merdeka 1',
            'postal_code' => '10110',
            'city' => 'Jakarta',
            'state' => 'DKI Jakarta',
            'phone' => '081234567890',
            'country_name' => 'Indonesia',
        ]);

        $order = Order::factory()->create([
            'customer_id' => $actor->id,
            'shipping_address_id' => $shippingAddress->id,
            'price_amount' => 230000,
            'currency_code' => 'IDR',
            'status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Pending,
        ]);

        $sourceShipment = OrderShipment::query()->create(array_merge([
            'order_id' => $order->id,
            'inventory_id' => $fromInventory->id,
            'carrier_code' => 'jne',
            'carrier_name' => 'JNE',
            'service_code' => 'REG',
            'service_name' => 'Reguler',
            'cost' => 12000,
            'currency_code' => 'IDR',
            'status' => 'pending',
        ], $sourceOverrides));

        $targetShipment = OrderShipment::query()->create([
            'order_id' => $order->id,
            'inventory_id' => $toInventory->id,
            'carrier_code' => 'jnt',
            'carrier_name' => 'J&T Express',
            'service_code' => 'EZ',
            'service_name' => 'Regular Service',
            'cost' => 18000,
            'currency_code' => 'IDR',
            'status' => 'ready',
        ]);

        $sourceLine = $sourceShipment->lines()->create([
            'purchasable_type' => $product->getMorphClass(),
            'purchasable_id' => $product->id,
            'qty' => 2,
        ]);

        $targetShipment->lines()->create([
            'purchasable_type' => $product->getMorphClass(),
            'purchasable_id' => $product->id,
            'qty' => 1,
        ]);

        $this->assertTrue(Schema::hasTable('order_shipments'));

        return compact('actor', 'fromInventory', 'toInventory', 'product', 'order', 'sourceShipment', 'targetShipment', 'sourceLine');
    }

    /**
     * @param  array<int, list<array<string, mixed>>>  $rates
     */
    private function fakeRates(array $rates): object
    {
        return new class($rates)
        {
            /** @var list<array{0: int|null, 1: int}> */
            public array $calls = [];

            /** @var list<array<string, mixed>> */
            public array $addresses = [];

            /** @param  array<int, list<array<string, mixed>>>  $rates */
            public function __construct(private readonly array $rates) {}

            /** @param  array<int, mixed>  $packages */
            public function handle(array $shippingAddress, array $packages, ?int $originInventoryId = null): array
            {
                $this->calls[] = [$originInventoryId, count($packages)];
                $this->addresses[] = $shippingAddress;

                return $this->rates[$originInventoryId] ?? [];
            }
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function rate(string $carrier, string $service, int $amount): array
    {
        return [
            'carrier_code' => $carrier,
            'carrier_name' => strtoupper($carrier),
            'service_code' => $service,
            'service_name' => $service,
            'amount' => $amount,
            'currency' => 'IDR',
        ];
    }
}
