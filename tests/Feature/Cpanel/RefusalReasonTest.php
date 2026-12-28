<?php

declare(strict_types=1);

namespace Tests\Feature\Cpanel;

use App\Actions\Account\UploadPaymentProof;
use App\Livewire\Shopper\OrderFinanceOpsPanel;
use App\Livewire\Shopper\Pages\ManualPaymentProofs;
use App\Livewire\Shopper\Pages\OrderReturns;
use App\Models\OrderPaymentProof;
use App\Models\OrderReturnRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\PaymentMethod;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The buyer reads why staff turned down a transfer proof or a return. The
 * reason field held a sentence already, and staff typing after it sent
 * "Mutasi belum ditemukan / nominal tidak sesuai.Bukti sama dengan ..."
 * (QA 2026-12-26). The field starts empty with an example as placeholder,
 * and a refusal without a reason is not sent.
 */
final class RefusalReasonTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_proof_refusal_starts_empty_and_needs_a_reason(): void
    {
        $proof = $this->proof();
        $queue = Livewire::actingAs($this->admin())->test(ManualPaymentProofs::class);

        $queue->mountTableAction('rejectProof', $proof)
            ->assertTableActionDataSet(['reason' => null])
            ->setTableActionData(['reason' => '  '])
            ->callMountedTableAction()
            ->assertHasTableActionErrors(['reason' => 'required']);
        $this->assertSame(OrderPaymentProof::STATUS_PENDING, $proof->fresh()->status);

        $queue->setTableActionData(['reason' => 'Bukti sama dengan pesanan lain.'])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors();
        $this->assertSame('Bukti sama dengan pesanan lain.', $proof->fresh()->verification_notes);
    }

    public function test_the_order_page_refuses_a_proof_only_with_a_reason(): void
    {
        $proof = $this->proof();
        $panel = Livewire::actingAs($this->admin())->test(OrderFinanceOpsPanel::class, ['order' => $proof->order]);

        $panel->call('rejectProof', $proof->id)->assertNotified('Tulis alasan penolakan.');
        $this->assertSame(OrderPaymentProof::STATUS_PENDING, $proof->fresh()->status);

        $panel->set('proofRejectReason', 'Nominal kurang Rp1.000.')->call('rejectProof', $proof->id);
        $this->assertSame('Nominal kurang Rp1.000.', $proof->fresh()->verification_notes);
    }

    public function test_a_return_refusal_starts_empty_and_needs_a_reason(): void
    {
        $return = $this->returnRequest();
        $queue = Livewire::actingAs($this->admin())->test(OrderReturns::class);

        $queue->mountTableAction('rejectReturn', $return)
            ->assertTableActionDataSet(['notes' => null])
            ->setTableActionData(['notes' => ''])
            ->callMountedTableAction()
            ->assertHasTableActionErrors(['notes' => 'required']);
        $this->assertSame(OrderReturnRequest::STATUS_REQUESTED, $return->fresh()->status);

        $queue->setTableActionData(['notes' => 'Masa garansi sudah lewat.'])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors();
        $this->assertSame('Masa garansi sudah lewat.', $return->fresh()->resolution_notes);
    }

    /** Review 3 finding 4: the order page sent the buyer "Ditolak oleh tim CS." */
    public function test_the_order_page_refuses_a_return_only_with_the_reason_staff_write(): void
    {
        $return = $this->returnRequest();
        $panel = Livewire::actingAs($this->admin())->test(OrderFinanceOpsPanel::class, ['order' => $return->order]);

        $panel->call('rejectReturn', $return->id)->assertNotified('Tulis alasan penolakan.');
        $panel->set("returnRejectReasons.{$return->id}", '   ')->call('rejectReturn', $return->id)->assertNotified('Tulis alasan penolakan.');
        $this->assertSame(OrderReturnRequest::STATUS_REQUESTED, $return->fresh()->status);

        $panel->set("returnRejectReasons.{$return->id}", ' Segel produk sudah dibuka. ')->call('rejectReturn', $return->id);
        $this->assertSame(OrderReturnRequest::STATUS_REJECTED, $return->fresh()->status);
        $this->assertSame('Segel produk sudah dibuka.', $return->fresh()->resolution_notes);
    }

    public function test_the_order_page_names_the_status_in_words(): void
    {
        $admin = $this->admin();
        $proof = $this->proof();
        Livewire::actingAs($admin)->test(OrderFinanceOpsPanel::class, ['order' => $proof->order])
            ->assertSee('Menunggu verifikasi')
            ->assertDontSeeText('pending');

        $return = $this->returnRequest();
        $return->update(['status' => OrderReturnRequest::STATUS_REJECTED]);
        Livewire::actingAs($admin)->test(OrderFinanceOpsPanel::class, ['order' => $return->order])
            ->assertSee('Ditolak')
            ->assertDontSeeText('rejected');
    }

    private function proof(): OrderPaymentProof
    {
        Storage::fake('local');
        $order = Order::factory()->create([
            'customer_id' => User::factory()->create()->id,
            'currency_code' => 'IDR',
            'price_amount' => 150000,
            'status' => OrderStatus::New,
            'payment_status' => PaymentStatus::Pending,
            'payment_method_id' => PaymentMethod::factory()->create(['driver' => 'manual', 'slug' => 'transfer-bca', 'is_enabled' => true])->id,
        ]);

        return resolve(UploadPaymentProof::class)->handle($order, $order->customer, UploadedFile::fake()->image('bukti.jpg'), 'Budi', 'BCA', 150000);
    }

    private function returnRequest(): OrderReturnRequest
    {
        $order = Order::factory()->create([
            'customer_id' => User::factory()->create()->id,
            'currency_code' => 'IDR',
            'price_amount' => 200000,
            'status' => OrderStatus::Completed,
            'payment_status' => PaymentStatus::Paid,
        ]);

        return OrderReturnRequest::query()->create([
            'order_id' => $order->id,
            'user_id' => $order->customer_id,
            'status' => OrderReturnRequest::STATUS_REQUESTED,
            'reason' => 'damaged',
            'items' => [],
        ]);
    }

    private function admin(): User
    {
        $this->configureShopperCpanel();
        $admin = User::factory()->create();
        Role::query()->firstOrCreate(['name' => config('shopper.admin.roles.admin'), 'guard_name' => 'web']);
        $admin->assignRole(config('shopper.admin.roles.admin'));

        return $admin;
    }
}
