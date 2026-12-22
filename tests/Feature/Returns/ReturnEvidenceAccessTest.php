<?php

declare(strict_types=1);

namespace Tests\Feature\Returns;

use App\Models\OrderReturnRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderItem;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Return evidence: the storefront form stores it (D-L2-001) and only the
 * owner and order staff can open it (D-L2-003).
 */
final class ReturnEvidenceAccessTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Order $order;

    private OrderItem $item;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->configureShopperCpanel();

        $this->owner = User::factory()->create(['email' => 'owner@example.com']);
        $this->order = Order::factory()->create([
            'customer_id' => $this->owner->id,
            'status' => OrderStatus::Completed,
            'payment_status' => PaymentStatus::Paid,
            'shipping_status' => ShippingStatus::Delivered,
            'price_amount' => 200000,
            'currency_code' => 'IDR',
        ]);
        $this->order->forceFill(['updated_at' => now(), 'created_at' => now()])->saveQuietly();
        $this->item = OrderItem::query()->create([
            'order_id' => $this->order->id,
            'name' => 'Kabel',
            'sku' => 'KBL-1',
            'quantity' => 2,
            'unit_price_amount' => 100000,
            'product_type' => 'product',
            'product_id' => 1,
        ]);
    }

    /**
     * @param  list<UploadedFile>  $evidence
     * @return array<string, mixed>
     */
    private function returnForm(array $evidence): array
    {
        return [
            'reason' => 'Rusak',
            'items' => [['order_item_id' => $this->item->id, 'qty' => 1]],
            'evidence' => $evidence,
        ];
    }

    private function staff(string $email, string ...$permissions): User
    {
        $user = User::factory()->create(['email' => $email]);
        $user->givePermissionTo(array_map(
            static fn (string $name): Permission => Permission::findByName($name),
            ['access_dashboard', ...$permissions],
        ));

        return $user;
    }

    public function test_storefront_return_stores_private_evidence_and_shows_its_link_to_the_owner(): void
    {
        $this->actingAs($this->owner)
            ->post(route('account.orders.returns.store', $this->order), $this->returnForm([
                UploadedFile::fake()->image('a.png', 10, 10),
            ]))
            ->assertSessionHasNoErrors();

        $return = OrderReturnRequest::query()->sole();
        $this->assertCount(1, (array) $return->evidence_paths);
        Storage::disk('local')->assertExists($return->evidence_paths[0]);

        $url = route('account.orders.returns.evidence', ['order' => $this->order, 'returnRequest' => $return->id, 'index' => 0]);
        $this->actingAs($this->owner)
            ->get(route('account.orders.show', $this->order))
            ->assertInertia(fn ($page) => $page->where('returnRequests.0.evidence_urls.0', $url));
    }

    public function test_storefront_return_rejects_html_and_oversized_evidence(): void
    {
        $this->actingAs($this->owner)
            ->post(route('account.orders.returns.store', $this->order), $this->returnForm([
                UploadedFile::fake()->createWithContent('x.html', '<script>alert(1)</script>'),
            ]))
            ->assertSessionHasErrors('evidence.0');

        $this->actingAs($this->owner)
            ->post(route('account.orders.returns.store', $this->order), $this->returnForm([
                UploadedFile::fake()->image('big.png')->size(6000),
            ]))
            ->assertSessionHasErrors('evidence.0');

        $this->assertSame(0, OrderReturnRequest::query()->count());
    }

    public function test_evidence_opens_only_for_the_owner_and_order_staff(): void
    {
        $this->actingAs($this->owner)
            ->post(route('account.orders.returns.store', $this->order), $this->returnForm([
                UploadedFile::fake()->image('a.png', 10, 10),
            ]))
            ->assertSessionHasNoErrors();
        $return = OrderReturnRequest::query()->sole();
        $params = ['order' => $this->order->id, 'returnRequest' => $return->id, 'index' => 0];
        $customerUrl = route('account.orders.returns.evidence', [...$params, 'order' => $this->order]);
        $staffUrl = route('shopper.orders.returns.evidence', $params);

        $this->actingAs($this->owner)->get($customerUrl)->assertOk();
        $this->actingAs($this->owner)
            ->get(route('account.orders.returns.evidence', [...$params, 'order' => $this->order, 'index' => 1]))
            ->assertNotFound();

        $other = User::factory()->create(['email' => 'other@example.com']);
        $this->actingAs($other)->get($customerUrl)->assertNotFound();
        // A storefront customer is sent back to the storefront (EnsureCpanelIsStaffOnly).
        $this->actingAs($other)->get($staffUrl)->assertRedirect(route('dashboard'));

        // Shopper renders its 403 as a redirect to the forbidden page.
        $this->actingAs($this->staff('browse@example.com', 'browse_orders'))
            ->get($staffUrl)
            ->assertRedirect(route('shopper.forbidden'));
        $this->actingAs($this->staff('reader@example.com', 'read_orders'))->get($staffUrl)->assertOk();
        // Editing an order does not grant reading its files (the invoice rule, OrderFileController).
        $this->actingAs($this->staff('editor@example.com', 'edit_orders'))
            ->get($staffUrl)
            ->assertRedirect(route('shopper.forbidden'));

        auth()->logout();
        $this->get($customerUrl)->assertRedirect(route('login'));
        $this->get($staffUrl)->assertRedirect();
    }

    public function test_return_queue_links_evidence_for_order_staff_only(): void
    {
        $this->actingAs($this->owner)
            ->post(route('account.orders.returns.store', $this->order), $this->returnForm([
                UploadedFile::fake()->image('a.png', 10, 10),
                UploadedFile::fake()->image('b.png', 10, 10),
            ]))
            ->assertSessionHasNoErrors();
        $return = OrderReturnRequest::query()->sole();
        $params = ['order' => $this->order->id, 'returnRequest' => $return->id];
        $first = route('shopper.orders.returns.evidence', [...$params, 'index' => 0]);
        $second = route('shopper.orders.returns.evidence', [...$params, 'index' => 1]);

        $this->actingAs($this->staff('reader@example.com', 'browse_orders', 'read_orders'))
            ->get(route('shopper.orders.returns'))
            ->assertOk()
            ->assertSee('#RMA-'.$return->id)
            ->assertSee($first, false)
            ->assertSee($second, false);

        $this->actingAs($this->staff('browse@example.com', 'browse_orders'))
            ->get(route('shopper.orders.returns'))
            ->assertOk()
            ->assertSee('#RMA-'.$return->id)
            ->assertDontSee('/evidence/', false);

        $this->actingAs($this->staff('editor@example.com', 'browse_orders', 'edit_orders'))
            ->get(route('shopper.orders.returns'))
            ->assertOk()
            ->assertSee('#RMA-'.$return->id)
            ->assertDontSee('/evidence/', false);
    }
}
