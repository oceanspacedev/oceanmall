<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Models\OrderPaymentProof;
use App\Models\OrderReturnRequest;
use App\Models\OrderShipment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Address;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * A signed-in customer cannot tell another customer's record from one that
 * does not exist: both get the same 404, in HTML and in JSON. On /cpanel a
 * customer is turned away the same way whatever the id.
 */
final class ForeignAndMissingRecordTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $stranger;

    private Order $order;

    private OrderPaymentProof $proof;

    private OrderReturnRequest $return;

    private OrderShipment $shipment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->withoutMiddleware(ThrottleRequests::class);
        config()->set('app.debug', false);

        $this->owner = User::factory()->create();
        $this->stranger = User::factory()->create();
        $this->order = Order::factory()->create([
            'customer_id' => $this->owner->id,
            'number' => 'ORD-OWNER-1',
            'currency_code' => 'IDR',
            'status' => OrderStatus::New,
            'payment_status' => PaymentStatus::Pending,
        ]);
        $this->proof = OrderPaymentProof::query()->create([
            'order_id' => $this->order->id,
            'user_id' => $this->owner->id,
            'status' => OrderPaymentProof::STATUS_PENDING,
            'disk' => 'local',
            'path' => 'proofs/owner.jpg',
            'original_name' => 'owner.jpg',
            'mime_type' => 'image/jpeg',
            'size' => 10,
        ]);
        $this->return = OrderReturnRequest::query()->create([
            'order_id' => $this->order->id,
            'user_id' => $this->owner->id,
            'reason' => 'damaged',
            'items' => [],
            'evidence_paths' => ['returns/owner.png'],
        ]);
        $this->shipment = OrderShipment::query()->create([
            'order_id' => $this->order->id,
            'inventory_id' => Inventory::factory()->create()->id,
            'carrier_code' => 'jne',
            'service_code' => 'REG',
            'status' => 'labeled',
        ]);
    }

    /**
     * The HTML and the JSON answer to a request, and the answer to an
     * Inertia page loaded before a deploy (a stale asset version).
     *
     * @return list<array{int, string, string|null}>
     */
    private function answers(User $user, string $method, string $uri, array $data = []): array
    {
        return array_map(static fn (TestResponse $response): array => [
            $response->getStatusCode(), (string) $response->getContent(), $response->headers->get('Vary'),
        ], [
            $this->actingAs($user)->call($method, $uri, $data),
            $this->actingAs($user)->json($method, $uri, $data),
            $this->actingAs($user)->call($method, $uri, $data, server: ['HTTP_X_INERTIA' => 'true', 'HTTP_X_INERTIA_VERSION' => 'stale']),
        ]);
    }

    private function assertSameAnswer(User $user, string $method, string $foreign, string $missing, int $status, array $data = []): void
    {
        $answer = $this->answers($user, $method, $foreign, $data);
        $other = $this->answers($user, $method, $missing, $data);

        // Another customer's code is found by route binding and refused later,
        // so its headers differ from a made-up code's. Codes cannot be
        // guessed; every id that can be is compared in full.
        if ($user->is($this->stranger) && str_contains($foreign, $this->order->public_id)) {
            [$answer, $other] = array_map(static fn (array $answers): array => array_map(
                static fn (array $one): array => array_slice($one, 0, 2),
                array_slice($answers, 0, 2),
            ), [$answer, $other]);
        }

        $this->assertSame($status, $answer[0][0], "{$method} {$foreign}");
        $this->assertSame($status, $answer[1][0], "{$method} {$foreign} (JSON)");
        $this->assertSame($answer, $other, "{$method} {$foreign} and {$missing} must not be told apart");
    }

    private function ordersOf(User $user): Order
    {
        return Order::factory()->create(['customer_id' => $user->id, 'currency_code' => 'IDR', 'status' => OrderStatus::New, 'payment_status' => PaymentStatus::Pending]);
    }

    public function test_a_strangers_order_and_a_missing_one_get_the_same_404(): void
    {
        $code = $this->order->public_id;
        $missing = (string) Str::uuid();

        foreach (['', '/invoice'] as $page) {
            $this->assertSameAnswer($this->stranger, 'GET', "/account/orders/{$code}{$page}", "/account/orders/{$missing}{$page}", 404);
            // The id of a link from before the code: only its owner is sent on.
            $this->assertSameAnswer($this->stranger, 'GET', "/account/orders/{$this->order->id}{$page}", "/account/orders/999999{$page}", 404);
        }
        $this->assertSameAnswer($this->stranger, 'GET', "/checkout/success/{$code}", "/checkout/success/{$missing}", 404);
        $this->assertSameAnswer($this->stranger, 'GET', "/checkout/success/{$this->order->id}", '/checkout/success/999999', 404);
        $this->assertSameAnswer($this->stranger, 'GET', "/account/orders/{$code}/payment-proofs/{$this->proof->id}", "/account/orders/{$missing}/payment-proofs/{$this->proof->id}", 404);
        $this->assertSameAnswer($this->stranger, 'GET', "/account/orders/{$code}/returns/{$this->return->id}/evidence/0", "/account/orders/{$missing}/returns/{$this->return->id}/evidence/0", 404);
        $this->assertSameAnswer($this->stranger, 'POST', "/account/orders/{$code}/shipments/{$this->shipment->id}/track", "/account/orders/{$missing}/shipments/{$this->shipment->id}/track", 404);
        foreach (['cancel', 'confirm-received', 'retry-payment', 'sync-payment', 'returns', 'payment-proof'] as $action) {
            $this->assertSameAnswer($this->stranger, 'POST', "/account/orders/{$code}/{$action}", "/account/orders/{$missing}/{$action}", 404);
            $this->assertSameAnswer($this->stranger, 'POST', "/account/orders/{$this->order->id}/{$action}", "/account/orders/999999/{$action}", 404);
        }
        // An id beyond any bigint never reaches the database as one.
        $this->assertSameAnswer($this->stranger, 'GET', '/account/orders/99999999999999999999999', '/account/orders/999999', 404);

        $this->assertSame(OrderStatus::New, $this->order->fresh()->status);
    }

    public function test_the_owner_gets_the_same_404_for_another_orders_record_and_a_missing_one(): void
    {
        $code = $this->order->public_id;
        $other = $this->ordersOf($this->stranger);
        // Files that exist: only the order scope keeps them from being served.
        Storage::fake('local');
        Storage::disk('local')->put('proofs/other.jpg', 'other');
        Storage::disk('local')->put('returns/other.png', 'other');
        $otherProof = $this->proof->replicate(['order_id'])->fill(['order_id' => $other->id, 'path' => 'proofs/other.jpg']);
        $otherProof->save();
        $otherReturn = $this->return->replicate()->fill(['order_id' => $other->id, 'evidence_paths' => ['returns/other.png']]);
        $otherReturn->save();
        $otherShipment = $this->shipment->replicate()->fill(['order_id' => $other->id]);
        $otherShipment->save();

        // {order} resolved: the missing record is a later parameter and nobody is redirected.
        $this->assertSameAnswer($this->owner, 'GET', "/account/orders/{$code}/payment-proofs/{$otherProof->id}", "/account/orders/{$code}/payment-proofs/999999", 404);
        $this->assertSameAnswer($this->owner, 'GET', "/account/orders/{$code}/returns/{$otherReturn->id}/evidence/0", "/account/orders/{$code}/returns/999999/evidence/0", 404);
        $this->assertSameAnswer($this->owner, 'POST', "/account/orders/{$code}/shipments/{$otherShipment->id}/track", "/account/orders/{$code}/shipments/999999/track", 404);

        // Ids beyond any bigint, and beyond PHP's int, are missing records too.
        $huge = str_repeat('9', 24);
        foreach (["payment-proofs/{$huge}", "returns/{$huge}/evidence/0", "returns/{$this->return->id}/evidence/{$huge}"] as $path) {
            $this->actingAs($this->owner)->get("/account/orders/{$code}/{$path}")->assertNotFound();
        }
        $this->actingAs($this->owner)->post("/account/orders/{$code}/shipments/{$huge}/track")->assertNotFound();
        $this->actingAs($this->owner)->delete("/account/addresses/{$huge}")->assertNotFound();

        // The app: another order's proof and a missing one.
        Sanctum::actingAs($this->owner);
        $foreign = $this->getJson("/api/v1/orders/{$this->order->number}/payment-proofs/{$otherProof->id}");
        $missing = $this->getJson("/api/v1/orders/{$this->order->number}/payment-proofs/999999");
        $foreign->assertNotFound();
        $this->assertSame($foreign->getContent(), $missing->getContent());
        $this->assertStringNotContainsString('PaymentProof', (string) $foreign->getContent());
        $this->getJson("/api/v1/orders/{$this->order->number}/payment-proofs/{$huge}")->assertNotFound();
    }

    /** The app's answer named the model class ("No query results for model [...Order]"). */
    public function test_the_app_answers_a_bare_404_for_a_strangers_order_or_parcel_and_a_missing_one(): void
    {
        Sanctum::actingAs($this->stranger);
        foreach (['', '/cancel', '/sync-payment', "/shipments/{$this->shipment->id}/track"] as $path) {
            $method = $path === '' ? 'GET' : 'POST';
            $foreign = $this->json($method, "/api/v1/orders/{$this->order->number}{$path}");
            $missing = $this->json($method, "/api/v1/orders/ORD-MISSING-1{$path}");

            $foreign->assertNotFound();
            $this->assertSame($foreign->getContent(), $missing->getContent(), "{$method} {$path}");
            $this->assertStringNotContainsString('model', (string) $foreign->getContent(), "{$method} {$path}");
        }

        // The owner asks for another order's parcel.
        $other = $this->ordersOf($this->stranger);
        $otherShipment = $this->shipment->replicate()->fill(['order_id' => $other->id]);
        $otherShipment->save();
        Sanctum::actingAs($this->owner);
        $foreign = $this->postJson("/api/v1/orders/{$this->order->number}/shipments/{$otherShipment->id}/track");
        $missing = $this->postJson("/api/v1/orders/{$this->order->number}/shipments/999999/track");

        $foreign->assertNotFound();
        $this->assertSame($foreign->getContent(), $missing->getContent());
        $this->assertStringNotContainsString('model', (string) $foreign->getContent());
        $this->assertSame(OrderStatus::New, $this->order->fresh()->status);
    }

    public function test_a_strangers_address_and_a_missing_one_get_the_same_404(): void
    {
        $address = Address::factory()->create(['user_id' => $this->owner->id, 'first_name' => 'Owner']);

        foreach ([['PATCH', '', ['first_name' => 'Taken']], ['DELETE', '', []], ['PATCH', '/default-shipping', []], ['PATCH', '/default-billing', []]] as [$method, $suffix, $data]) {
            $this->assertSameAnswer($this->stranger, $method, "/account/addresses/{$address->id}{$suffix}", "/account/addresses/999999{$suffix}", 404, $data);

            Sanctum::actingAs($this->stranger);
            $foreign = $this->json($method, "/api/v1/addresses/{$address->id}{$suffix}", $data);
            $missing = $this->json($method, "/api/v1/addresses/999999{$suffix}", $data);
            $foreign->assertNotFound();
            $this->assertSame($foreign->getContent(), $missing->getContent(), "API {$method} {$suffix}");
        }

        $this->assertSame('Owner', $address->fresh()?->first_name);
    }

    public function test_a_customer_on_cpanel_gets_the_same_answer_for_any_id(): void
    {
        $this->configureShopperCpanel();
        $customer = $this->stranger;
        $order = $this->order->id;

        foreach ([
            ["/cpanel/orders/{$order}/invoice", '/cpanel/orders/999999/invoice'],
            ["/cpanel/orders/{$order}/payment-proofs/{$this->proof->id}", "/cpanel/orders/999999/payment-proofs/{$this->proof->id}"],
            ["/cpanel/orders/{$order}/returns/{$this->return->id}/evidence/0", "/cpanel/orders/999999/returns/{$this->return->id}/evidence/0"],
            ["/cpanel/orders/{$order}/packing-slip", '/cpanel/orders/999999/packing-slip'],
            ["/cpanel/orders/{$order}/detail", '/cpanel/orders/999999/detail'],
            ["/cpanel/customers/{$this->owner->id}/show", '/cpanel/customers/999999/show'],
        ] as [$existing, $missing]) {
            $answer = $this->answers($customer, 'GET', $existing);
            $this->assertNotSame(404, $answer[0][0], $existing);
            $this->assertSame($answer, $this->answers($customer, 'GET', $missing), "{$existing} and {$missing} must not be told apart");
        }
    }

    public function test_staff_still_get_the_order_or_a_404(): void
    {
        $this->configureShopperCpanel();
        Role::query()->firstOrCreate(['name' => config('shopper.admin.roles.admin'), 'guard_name' => 'web']);
        $admin = User::factory()->create();
        $admin->assignRole(config('shopper.admin.roles.admin'));

        $this->actingAs($admin)->get("/cpanel/orders/{$this->order->id}/invoice")->assertOk()->assertSee('ORD-OWNER-1');
        $this->actingAs($admin)->get('/cpanel/orders/999999/invoice')->assertNotFound();
    }
}
