<?php

declare(strict_types=1);

namespace Tests\Feature\Midtrans;

use App\Integrations\Midtrans\Support\MidtransOrderState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Order;
use Tests\TestCase;

/**
 * Two checkouts once shared ORD-20261217-000096. The 2026_12_17_000100
 * migration left it to the first order and renumbered the second one
 * "{number}-{id}" (metadata.renumbered_from). Both took a Midtrans attempt
 * under the shared number before: ORD-20261217-000096 and, Midtrans having
 * refused the same id twice, ORD-20261217-000096~2. Each attempt is found
 * by its transaction row and pays its own order; an attempt without one is
 * not guessed from the shared number.
 */
final class MidtransRenumberedOrderTest extends TestCase
{
    use InteractsWithMidtrans;
    use RefreshDatabase;

    private const string SHARED = 'ORD-20261217-000096';

    private Order $kept;

    private Order $renumbered;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withMidtrans();

        $this->kept = $this->initiatedOrder(self::SHARED, attributes: ['number' => self::SHARED]);
        $this->renumbered = $this->initiatedOrder(self::SHARED.'~2', attributes: ['number' => 'ORD-BEFORE-UPGRADE']);
        $this->renumbered->forceFill([
            'number' => self::SHARED.'-'.$this->renumbered->id,
            'renumbered_from' => self::SHARED,
        ])->save();
    }

    public function test_each_attempt_taken_under_the_shared_number_pays_its_own_order(): void
    {
        Http::fake(fn (Request $request) => Http::response(
            $this->statusBody(str_contains($request->url(), '~2') ? self::SHARED.'~2' : self::SHARED, 'settlement'),
        ));

        $this->postNotification($this->statusBody(self::SHARED.'~2', 'settlement'))->assertOk()->assertJson(['status' => 'handled']);

        $this->assertSame(PaymentStatus::Paid, $this->renumbered->refresh()->payment_status);
        $this->assertSame(PaymentStatus::Pending, $this->kept->refresh()->payment_status);

        $this->postNotification($this->statusBody(self::SHARED, 'settlement'))->assertOk()->assertJson(['status' => 'handled']);

        $this->assertSame(PaymentStatus::Paid, $this->kept->refresh()->payment_status);
    }

    public function test_an_attempt_without_its_transaction_row_is_not_given_to_the_order_that_kept_the_number(): void
    {
        Exceptions::fake();
        Http::fake([self::API.'*' => Http::response($this->statusBody(self::SHARED.'~3', 'settlement'))]);

        $this->postNotification($this->statusBody(self::SHARED.'~3', 'settlement'))->assertOk()->assertJson(['status' => 'ignored']);

        $this->assertSame(PaymentStatus::Pending, $this->kept->refresh()->payment_status);
        $this->assertSame(PaymentStatus::Pending, $this->renumbered->refresh()->payment_status);
        Http::assertNothingSent();
        Exceptions::assertReported(static fn (RuntimeException $e): bool => str_contains($e->getMessage(), 'was shared by two orders'));
    }

    public function test_an_attempt_without_its_transaction_row_is_still_refused_after_the_renumbered_order_is_soft_deleted(): void
    {
        $this->renumbered->delete();

        Exceptions::fake();
        Http::fake([self::API.'*' => Http::response($this->statusBody(self::SHARED.'~3', 'settlement'))]);

        $this->postNotification($this->statusBody(self::SHARED.'~3', 'settlement'))->assertOk()->assertJson(['status' => 'ignored']);

        $this->assertSame(PaymentStatus::Pending, $this->kept->refresh()->payment_status);
        Http::assertNothingSent();
        Exceptions::assertReported(static fn (RuntimeException $e): bool => str_contains($e->getMessage(), 'was shared by two orders'));
    }

    public function test_an_attempt_without_its_transaction_row_is_still_refused_when_a_long_id_truncates_the_number_below_twenty_chars(): void
    {
        $longShared = str_repeat('L', 32);
        $keptLong = $this->initiatedOrder($longShared, attributes: ['number' => $longShared]);
        $renumberedLong = $this->initiatedOrder($longShared.'~2', attributes: ['number' => 'ORD-LONG-BEFORE']);
        // Simulate a 15-digit id suffix leaving only 16 chars of the original number.
        $renumberedLong->forceFill([
            'number' => substr($longShared, 0, 16).'-123456789012345',
            'renumbered_from' => $longShared,
        ])->save();

        Exceptions::fake();
        Http::fake([self::API.'*' => Http::response($this->statusBody($longShared.'~3', 'settlement'))]);

        $this->postNotification($this->statusBody($longShared.'~3', 'settlement'))->assertOk()->assertJson(['status' => 'ignored']);

        $this->assertSame(PaymentStatus::Pending, $keptLong->refresh()->payment_status);
        $this->assertSame(PaymentStatus::Pending, $renumberedLong->refresh()->payment_status);
        Http::assertNothingSent();
        Exceptions::assertReported(static fn (RuntimeException $e): bool => str_contains($e->getMessage(), 'was shared by two orders'));
    }

    /**
     * Even when "ORD/123/2" was never renumbered (no metadata.renumbered_from),
     * its Midtrans attempt "ORD-123-2~2" normalizes to the same base as the
     * renumbered order "ORD-123-2". Without a transaction row, the fallback
     * must refuse instead of crediting order 2.
     */
    public function test_an_attempt_matching_another_current_orders_normalized_number_is_refused(): void
    {
        $order1 = $this->initiatedOrder('ORD-123', attributes: ['number' => 'ORD-123']);
        $order2 = $this->initiatedOrder('ORD-123~2', attributes: ['number' => 'ORD-123-BEFORE']);
        $order2->forceFill([
            'number' => 'ORD-123-2',
            'renumbered_from' => 'ORD-123',
        ])->save();
        $order3 = $this->initiatedOrder('ORD-123-2', attributes: ['number' => 'ORD/123/2']);

        Exceptions::fake();
        Http::fake([self::API.'*' => Http::response($this->statusBody('ORD-123-2~2', 'settlement'))]);

        $this->postNotification($this->statusBody('ORD-123-2~2', 'settlement'))->assertOk()->assertJson(['status' => 'ignored']);

        $this->assertSame(PaymentStatus::Pending, $order1->refresh()->payment_status);
        $this->assertSame(PaymentStatus::Pending, $order2->refresh()->payment_status);
        $this->assertSame(PaymentStatus::Pending, $order3->refresh()->payment_status);
        Http::assertNothingSent();
        Exceptions::assertReported(static fn (RuntimeException $e): bool => str_contains($e->getMessage(), 'matches another order'));
    }

    public function test_an_attempt_whose_normalized_number_collides_with_another_orders_number_is_refused(): void
    {
        $order1 = $this->initiatedOrder('ORD-123', attributes: ['number' => 'ORD-123']);
        $order2 = $this->initiatedOrder('ORD-123~2', attributes: ['number' => 'ORD-123-BEFORE']);
        $order2->forceFill([
            'number' => 'ORD-123-2',
            'renumbered_from' => 'ORD-123',
        ])->save();

        $this->initiatedOrder('ORD-123-2', attributes: ['number' => 'ORD/123/2']);
        $order4 = $this->initiatedOrder('ORD-123-2~2', attributes: ['number' => 'ORD/123/2-BEFORE']);
        $order4->forceFill([
            'number' => 'ORD/123/2-'.$order4->id,
            'renumbered_from' => 'ORD/123/2',
        ])->save();

        Exceptions::fake();
        Http::fake([self::API.'*' => Http::response($this->statusBody('ORD-123-2~3', 'settlement'))]);

        $this->postNotification($this->statusBody('ORD-123-2~3', 'settlement'))->assertOk()->assertJson(['status' => 'ignored']);

        $this->assertSame(PaymentStatus::Pending, $order1->refresh()->payment_status);
        $this->assertSame(PaymentStatus::Pending, $order2->refresh()->payment_status);
        $this->assertSame(PaymentStatus::Pending, $order4->refresh()->payment_status);
        Http::assertNothingSent();
        Exceptions::assertReported(static fn (RuntimeException $e): bool => str_contains($e->getMessage(), 'matches another order'));
    }

    public function test_an_attempt_without_its_transaction_row_is_refused_for_case_variant_renumbered_orders_on_mysql(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Case-insensitive order number collisions only happen on MySQL.');
        }

        $keptUpper = $this->initiatedOrder('ORD-CASE-SHARED~2', attributes: ['number' => 'ORD-CASE-SHARED']);
        $renumberedMixed = $this->initiatedOrder('Ord-Case-Shared~9', attributes: ['number' => 'ORD-CASE-BEFORE']);
        $renumberedMixed->forceFill([
            'number' => 'Ord-Case-Shared-'.$renumberedMixed->id,
            'renumbered_from' => 'Ord-Case-Shared',
        ])->save();

        Exceptions::fake();
        Http::fake([self::API.'*' => Http::response($this->statusBody('Ord-Case-Shared~2', 'settlement'))]);

        // Must NOT match $keptUpper's "ORD-CASE-SHARED~2" transaction case-insensitively,
        // and must be blocked by wasShared() instead of crediting $keptUpper.
        $this->postNotification($this->statusBody('Ord-Case-Shared~2', 'settlement'))->assertOk()->assertJson(['status' => 'ignored']);

        $this->assertSame(PaymentStatus::Pending, $keptUpper->refresh()->payment_status);
        $this->assertSame(PaymentStatus::Pending, $renumberedMixed->refresh()->payment_status);
        Http::assertNothingSent();
        Exceptions::assertReported(static fn (RuntimeException $e): bool => str_contains($e->getMessage(), 'was shared by two orders'));
    }

    public function test_concurrent_payment_metadata_write_never_erases_renumbered_from_and_pre_migration_duplicates_are_blocked(): void
    {
        // Stale metadata overwrite must never erase sh_orders.renumbered_from.
        $stale = Order::query()->findOrFail($this->renumbered->id);
        MidtransOrderState::write($stale, ['transaction_status' => 'pending']);
        $this->assertSame(self::SHARED, $this->renumbered->fresh()->renumbered_from);

        // Even before migration sets renumbered_from (two orders still share ORD-INFLIGHT),
        // orderByNumber() checks competing current numbers first and blocks fallback.
        $migration = require database_path('migrations/2026_12_17_000100_enforce_unique_order_number.php');
        $ids = [];

        try {
            $migration->down();
            $o1 = $this->initiatedOrder('ORD-INFLIGHT', attributes: ['number' => 'ORD-INFLIGHT']);
            $o2 = $this->initiatedOrder('ORD-INFLIGHT~9', attributes: ['number' => 'ORD-INFLIGHT']);
            $ids = [$o1->id, $o2->id];

            Exceptions::fake();
            Http::fake([self::API.'*' => Http::response($this->statusBody('ORD-INFLIGHT~2', 'settlement'))]);

            $this->postNotification($this->statusBody('ORD-INFLIGHT~2', 'settlement'))->assertOk()->assertJson(['status' => 'ignored']);

            $this->assertSame(PaymentStatus::Pending, $o1->refresh()->payment_status);
            $this->assertSame(PaymentStatus::Pending, $o2->refresh()->payment_status);
            Http::assertNothingSent();
            Exceptions::assertReported(static fn (RuntimeException $e): bool => str_contains($e->getMessage(), 'matches another order'));
        } finally {
            if ($ids !== []) {
                DB::table(shopper_table('payment_transactions'))->whereIn('order_id', $ids)->delete();
                DB::table(shopper_table('orders'))->whereIn('id', $ids)->delete();
            }
            $migration->up();
        }
    }

    public function test_an_attempt_without_its_transaction_row_still_finds_an_order_whose_number_was_never_shared(): void
    {
        $alone = $this->midtransOrder(attributes: ['number' => 'ORD-20261217-000097']);
        Http::fake([self::API.'*' => Http::response($this->statusBody('ORD-20261217-000097~2', 'settlement'))]);

        $this->postNotification($this->statusBody('ORD-20261217-000097~2', 'settlement'))->assertOk()->assertJson(['status' => 'handled']);

        $this->assertSame(PaymentStatus::Paid, $alone->refresh()->payment_status);
    }
}
