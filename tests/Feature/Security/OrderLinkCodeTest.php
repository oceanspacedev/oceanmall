<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Enums\OrderNotificationType;
use App\Models\OrderPaymentProof;
use App\Models\User;
use App\Notifications\OrderStatusMail;
use App\Notifications\OrderStatusNotification;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Order;
use Tests\TestCase;

/**
 * Web order links name the order by a random code (sh_orders.public_id), not
 * by its id, so a link does not tell how many orders the store has or let
 * anyone walk them. Links sent before the code keep working for their owner.
 */
final class OrderLinkCodeTest extends TestCase
{
    use RefreshDatabase;

    private const string UUID_V4 = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    private function order(User $customer, array $attributes = []): Order
    {
        return Order::factory()->create([
            'customer_id' => $customer->id,
            'currency_code' => 'IDR',
            'status' => OrderStatus::New,
            'payment_status' => PaymentStatus::Pending,
            ...$attributes,
        ]);
    }

    private function proof(Order $order): OrderPaymentProof
    {
        return OrderPaymentProof::query()->create([
            'order_id' => $order->id,
            'user_id' => $order->customer_id,
            'status' => OrderPaymentProof::STATUS_PENDING,
            'disk' => 'local',
            'path' => 'proofs/'.Str::random(8).'.jpg',
            'original_name' => 'proof.jpg',
            'mime_type' => 'image/jpeg',
            'size' => 10,
        ]);
    }

    public function test_every_order_gets_its_own_random_code(): void
    {
        $customer = User::factory()->create();
        $first = $this->order($customer);
        $second = $this->order($customer);
        $given = $this->order($customer, ['public_id' => '0f8fad5b-d9cb-469f-a165-70867728950e']);

        $this->assertMatchesRegularExpression(self::UUID_V4, (string) $first->public_id);
        $this->assertMatchesRegularExpression(self::UUID_V4, (string) $second->public_id);
        $this->assertNotSame($first->public_id, $second->public_id);
        $this->assertSame('0f8fad5b-d9cb-469f-a165-70867728950e', $given->fresh()->public_id, 'A code given at creation stays.');

        $this->expectException(UniqueConstraintViolationException::class);
        $this->order($customer, ['public_id' => $first->public_id]);
    }

    public function test_every_order_link_the_store_produces_carries_the_code(): void
    {
        $customer = User::factory()->create();
        $order = $this->order($customer);
        $proof = $this->proof($order);
        $code = (string) $order->public_id;
        $page = url('/account/orders/'.$code);

        $this->assertSame($page, route('account.orders.show', $order));
        $this->assertSame(url('/checkout/success/'.$code), route('shop.checkout.success', $order));
        $this->assertSame($page, (new OrderStatusMail($order, OrderNotificationType::Paid))->toMail($customer)->viewData['url']);
        $this->assertSame($page, (new OrderStatusNotification($order, OrderNotificationType::Paid))->toDatabase($customer)['url']);

        $this->actingAs($customer)->get('/account/orders/'.$code)
            ->assertOk()
            ->assertInertia(fn (Assert $p) => $p
                ->component('account/order-show')
                ->where('order.public_id', $code)
                ->where('paymentProofs.0.file_url', url('/account/orders/'.$code.'/payment-proofs/'.$proof->id)));
        $this->actingAs($customer)->get('/account/orders')
            ->assertInertia(fn (Assert $p) => $p->where('orders.data.0.public_id', $code));
        $this->actingAs($customer)->get('/dashboard')
            ->assertInertia(fn (Assert $p) => $p->where('recentOrders.0.public_id', $code));
        $this->actingAs($customer)->get('/checkout/success/'.$code)
            ->assertInertia(fn (Assert $p) => $p->where('order.public_id', $code));

        Sanctum::actingAs($customer);
        $api = $this->getJson('/api/v1/orders/'.$order->number)->assertOk();
        $this->assertSame($code, $api->json('data.public_id'));
        $this->assertStringContainsString('/orders/id/'.$code.'/invoice/signed?', (string) $api->json('data.invoice_url'));
    }

    public function test_an_old_numeric_link_takes_its_owner_to_the_code(): void
    {
        $customer = User::factory()->create();
        $order = $this->order($customer);
        $proof = $this->proof($order);
        $code = (string) $order->public_id;

        $this->actingAs($customer)->get('/account/orders/'.$order->id.'?tab=all&x=1')
            ->assertStatus(302)
            ->assertRedirect(url('/account/orders/'.$code.'?tab=all&x=1'));
        $this->actingAs($customer)->get('/account/orders/'.$order->id.'/invoice?download=1')
            ->assertRedirect(url('/account/orders/'.$code.'/invoice?download=1'));
        $this->actingAs($customer)->get('/checkout/success/'.$order->id)
            ->assertRedirect(url('/checkout/success/'.$code));
        $this->actingAs($customer)->get('/account/orders/'.$order->id.'/payment-proofs/'.$proof->id)
            ->assertRedirect(url('/account/orders/'.$code.'/payment-proofs/'.$proof->id));

        // A page opened before the deploy posts again to the code: 307 keeps the method and the body.
        $this->actingAs($customer)->post('/account/orders/'.$order->id.'/cancel', ['reason' => 'x'])
            ->assertStatus(307)
            ->assertRedirect(url('/account/orders/'.$code.'/cancel'));
        $this->assertSame(OrderStatus::New, $order->fresh()->status, 'The redirect itself changes nothing.');
    }

    public function test_the_signed_invoice_checks_the_signature_before_it_looks_for_the_order(): void
    {
        $customer = User::factory()->create();
        $order = $this->order($customer, ['number' => 'ORD-SIGNED-1']);
        $code = (string) $order->public_id;

        $this->get(URL::temporarySignedRoute('orders.invoice.signed', now()->addHour(), ['order' => $code]))
            ->assertOk()
            ->assertSee('ORD-SIGNED-1');
        // Signed with the id before the code: open until it expires.
        $old = URL::temporarySignedRoute('orders.invoice.signed', now()->addHour(), ['order' => $order->id]);
        $this->assertStringContainsString('/orders/id/'.$order->id.'/invoice/signed', $old);
        $this->get($old)->assertOk()->assertSee('ORD-SIGNED-1');
        $this->get(URL::temporarySignedRoute('orders.invoice.signed', now()->addHour(), ['order' => (string) Str::uuid()]))
            ->assertNotFound();

        $ordersRead = 0;
        DB::listen(static function ($query) use (&$ordersRead): void {
            $ordersRead += str_contains($query->sql, shopper_table('orders')) ? 1 : 0;
        });
        $answers = array_map(function (string $uri): array {
            $response = $this->get($uri);

            return [$response->getStatusCode(), $response->getContent()];
        }, [
            '/orders/id/'.$code.'/invoice/signed',
            '/orders/id/'.Str::uuid().'/invoice/signed',
            '/orders/id/'.$order->id.'/invoice/signed',
            '/orders/id/999999/invoice/signed',
            '/orders/id/99999999999999999999999/invoice/signed',
        ]);

        $this->assertSame(403, $answers[0][0]);
        $this->assertCount(1, array_unique(array_map('serialize', $answers)), 'Unsigned: an existing order and a missing one answer alike.');
        $this->assertSame(0, $ordersRead, 'No unsigned request reads the orders table.');
    }

    public function test_the_app_payment_return_page_links_the_number_from_the_url_without_a_lookup(): void
    {
        $order = $this->order(User::factory()->create(), ['number' => 'ORD-20261222-000001']);
        // Clears Livewire's asset injection left over by an earlier test in this process.
        $this->get('/payment/return/mobile/ORD-WARM-UP')->assertOk();

        $queries = 0;
        DB::listen(static function () use (&$queries): void {
            $queries++;
        });

        $real = $this->get('/payment/return/mobile/'.$order->number)
            ->assertOk()
            ->assertHeader('Content-Type', 'text/html; charset=UTF-8')
            ->assertSee('content="0;url=oceanmall://order/ORD-20261222-000001"', false)
            ->assertSee('<a href="oceanmall://order/ORD-20261222-000001">Buka Pesanan ORD-20261222-000001</a>', false);
        $invented = $this->get('/payment/return/mobile/ORD-20261222-099999')->assertOk();

        $this->assertSame(
            str_replace('ORD-20261222-000001', 'ORD-20261222-099999', (string) $real->getContent()),
            $invented->getContent(),
            'A real and an invented number get the same page.',
        );
        $this->assertSame(0, $queries);
        $this->assertSame([], $real->headers->getCookies(), 'Stateless: no session.');
        $this->assertSame(route('payment.return.mobile', ['order' => 'ORD-1']), url('/payment/return/mobile/ORD-1'));
        $this->get('/payment/return/mobile/'.rawurlencode('<b>x</b>'))->assertNotFound();
        $this->get('/payment/return/mobile/'.str_repeat('A', 33))->assertNotFound();
    }

    public function test_the_upgrade_gives_every_order_a_code_once_and_can_run_again(): void
    {
        $migration = require database_path('migrations/2026_12_22_000100_add_public_id_to_orders.php');
        $orders = shopper_table('orders');
        $customer = User::factory()->create();
        $kept = $this->order($customer);
        $plain = $this->order($customer);
        $deleted = $this->order($customer);
        $deleted->delete();
        DB::table($orders)->whereIn('id', [$plain->id, $deleted->id])->update(['public_id' => null, 'updated_at' => '2026-01-02 03:04:05']);

        try {
            $migration->up();

            $codes = DB::table($orders)->pluck('public_id', 'id');
            $this->assertSame($kept->public_id, $codes[$kept->id], 'A code already given stays.');
            $this->assertMatchesRegularExpression(self::UUID_V4, (string) $codes[$plain->id]);
            $this->assertMatchesRegularExpression(self::UUID_V4, (string) $codes[$deleted->id], 'Soft-deleted orders too.');
            $this->assertCount(3, $codes->unique());
            $this->assertSame('2026-01-02 03:04:05', (string) DB::table($orders)->where('id', $plain->id)->value('updated_at'));

            // An interrupted run: the index not yet added and a row without a code.
            Schema::table($orders, static fn ($table) => $table->dropUnique($orders.'_public_id_unique'));
            DB::table($orders)->where('id', $plain->id)->update(['public_id' => null]);
            $before = DB::table($orders)->pluck('public_id', 'id');

            $migration->up();

            $after = DB::table($orders)->pluck('public_id', 'id');
            $this->assertSame($before[$kept->id], $after[$kept->id]);
            $this->assertSame($before[$deleted->id], $after[$deleted->id]);
            $this->assertMatchesRegularExpression(self::UUID_V4, (string) $after[$plain->id]);
            $this->assertTrue(Schema::hasIndex($orders, $orders.'_public_id_unique'));

            $migration->up();
            $this->assertEquals($after, DB::table($orders)->pluck('public_id', 'id'), 'Run again: nothing changes.');
        } finally {
            $migration->up();
        }
    }
}
