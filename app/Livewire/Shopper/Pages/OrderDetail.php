<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\Pages;

use App\Actions\Orders\CancelOrderWithProviders;
use App\Actions\Orders\ClaimBankTransfer;
use App\Actions\Orders\MarkOrderPaid;
use App\Actions\Orders\RemitCodOrder;
use App\Actions\Orders\SyncOrderPayment;
use App\Actions\Shipping\NormalizeShipmentStatus;
use App\Livewire\Shopper\Forms\MoneyInput;
use App\Models\OrderNote;
use App\Models\OrderShipment;
use App\Models\User;
use App\Payment\Contracts\ExpiresPayments;
use App\Payment\PaymentActions;
use App\Shipping\ParcelHandover;
use App\Shipping\ShipmentMetadata;
use App\Shipping\ShippingCapabilities;
use App\Support\OrderPaymentType;
use App\Support\OrderRefunds;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\On;
use RuntimeException;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Events\Orders\OrderCompleted;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderShipping;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Livewire\Pages\Order\Detail as ShopperOrderDetail;
use Throwable;

/**
 * Shopper's order detail, deciding per order: an order whose payment driver
 * reconciles with its provider (App\Payment\Contracts\ReconcilesPayments) is
 * marked paid by asking that provider, and an order whose shipments are
 * fulfilled by a provider (FulfillsShipments) completes when the provider
 * reports delivery. Manual / COD orders keep Shopper's own actions even
 * while a provider is configured for other orders, except cancel / archive:
 * every order is cancelled through CancelOrderWithProviders.
 */
final class OrderDetail extends ShopperOrderDetail
{
    private const string CANCEL_REASON = 'Dibatalkan oleh toko';

    #[On('order.updated')]
    public function refreshOrder(): void
    {
        $this->order->refresh();
    }

    public function startProcessingAction(): Action
    {
        // An unpaid order (a card authorized but not captured included) taken
        // into process never expires (only a new one does) and keeps its
        // stock reserved for a buyer who may never pay.
        return parent::startProcessingAction()
            ->authorize('manage-order-fulfillment')
            ->visible($this->order->isNew()
                && (OrderRefunds::holdsMoney($this->order) || OrderPaymentType::isCod($this->order)));
    }

    public function markPaidAction(): Action
    {
        $action = parent::markPaidAction()->authorize('orders-mark-paid');
        $reconciler = resolve(PaymentActions::class)->reconciler($this->order);

        if ($reconciler === null) {
            // Only a manual transfer or COD is confirmed by hand. A gateway
            // order (a card, or a gateway whose key is gone) is settled by
            // its gateway, whatever its method's metadata says now: a
            // reference typed here would let the gateway's own capture land
            // on an order already marked paid. A method edited to COD since
            // keeps its button, disabled, so staff see why it does not apply.
            if (! self::paidByHand($this->order)) {
                $method = $this->order->paymentMethod;

                return $action
                    ->label('Konfirmasi Dana COD Diterima')
                    ->visible(($this->order->isPaymentPending() || $this->order->isPaymentAuthorized())
                        && $method instanceof PaymentMethod
                        && OrderPaymentType::methodIsCod($method))
                    ->disabled()
                    ->tooltip('Pesanan ini dibayar lewat penyedia pembayaran: lunas hanya dari konfirmasi penyedia tersebut.')
                    ->action(static function (): void {
                        Notification::make()
                            ->title('Gagal menandai pesanan lunas.')
                            ->body('Pesanan ini dibayar lewat penyedia pembayaran: lunas hanya dari konfirmasi penyedia tersebut.')
                            ->danger()
                            ->send();
                    });
            }

            if (OrderPaymentType::isCod($this->order)) {
                return $action
                    ->label('Konfirmasi Dana COD Diterima')
                    ->requiresConfirmation()
                    ->schema([
                        TextInput::make('reference')
                            ->label('Referensi Setoran COD')
                            ->default('cod-remit-'.$this->order->number),
                        Textarea::make('notes')
                            ->label('Catatan Verifikasi')
                            ->rows(2),
                    ])
                    ->action(function (array $data): void {
                        $actor = Auth::user();
                        if ($actor instanceof User) {
                            try {
                                DB::transaction(function () use ($actor, $data): void {
                                    $order = Order::query()->lockForUpdate()->findOrFail($this->order->id);

                                    if (! self::paidByHand($order)) {
                                        throw new RuntimeException('Pesanan ini dibayar lewat penyedia pembayaran: lunas hanya dari konfirmasi penyedia tersebut.');
                                    }

                                    resolve(RemitCodOrder::class)->handle(
                                        $order,
                                        $actor,
                                        $data['reference'] ?? null,
                                        $data['notes'] ?? null,
                                    );
                                });
                            } catch (RuntimeException $e) {
                                Notification::make()
                                    ->title('Gagal mengonfirmasi dana COD.')
                                    ->body($e->getMessage())
                                    ->danger()
                                    ->send();

                                return;
                            }

                            $this->order->refresh();
                            $this->dispatch('order.updated');
                        }

                        Notification::make()
                            ->title('Dana COD dikonfirmasi lunas.')
                            ->success()
                            ->send();
                    });
            }

            return $action
                ->requiresConfirmation()
                ->schema([
                    MoneyInput::make('verified_amount')
                        ->currency((string) $this->order->currency_code)
                        ->label('Nominal Diterima')
                        ->default((int) $this->order->price_amount),
                    TextInput::make('bank_reference')
                        ->label('Nomor Referensi Mutasi')
                        ->required()
                        ->maxLength(ClaimBankTransfer::MAX_REFERENCE_LENGTH),
                    Textarea::make('notes')
                        ->label('Catatan Verifikasi Finance')
                        ->rows(2),
                ])
                ->action(function (array $data): void {
                    $actor = Auth::user();
                    $amount = isset($data['verified_amount']) && is_numeric($data['verified_amount'])
                        ? (int) $data['verified_amount']
                        : (int) $this->order->price_amount;

                    try {
                        DB::transaction(function () use ($data, $actor, $amount): void {
                            $order = Order::query()->lockForUpdate()->findOrFail($this->order->id);

                            if (! self::paidByHand($order)) {
                                throw new RuntimeException('Pesanan ini dibayar lewat penyedia pembayaran: lunas hanya dari konfirmasi penyedia tersebut.');
                            }

                            $reference = ClaimBankTransfer::reference($data['bank_reference'] ?? null, $order);
                            resolve(ClaimBankTransfer::class)->handle($order, $reference);

                            $outcome = resolve(MarkOrderPaid::class)->handle(
                                order: $order,
                                driver: 'manual',
                                reference: $reference,
                                confirmedAmount: $amount,
                                transactionMetadata: array_filter([
                                    'verified_by' => $actor?->id,
                                    'notes' => $data['notes'] ?? null,
                                ], static fn (mixed $v): bool => $v !== null && $v !== ''),
                            );

                            if ($outcome !== MarkOrderPaid::HANDLED) {
                                throw new RuntimeException(match ($outcome) {
                                    MarkOrderPaid::AMOUNT_MISMATCH => 'Nominal diterima tidak cocok dengan total tagihan pesanan.',
                                    MarkOrderPaid::ALREADY_PROCESSED => 'Pesanan sudah lunas.',
                                    default => 'Pesanan sudah dibatalkan.',
                                });
                            }

                            OrderNote::query()->create([
                                'order_id' => $order->id,
                                'user_id' => $actor?->id,
                                'type' => OrderNote::TYPE_AUDIT,
                                'body' => sprintf('Pembayaran manual dikonfirmasi lunas (Ref: %s).', $reference),
                            ]);
                        });
                    } catch (RuntimeException $e) {
                        Notification::make()->title('Gagal menandai pesanan lunas.')->body($e->getMessage())->danger()->send();

                        return;
                    }

                    $this->order->refresh();
                    $this->dispatch('order.updated');

                    Notification::make()
                        ->title(__('shopper::pages/orders.notifications.paid'))
                        ->success()
                        ->send();
                });
        }

        $provider = $this->paymentProviderName();

        return $action
            ->label("Sinkronkan pembayaran {$provider}")
            ->action(function () use ($provider): void {
                $result = resolve(SyncOrderPayment::class)->handle($this->order);
                $this->order->refresh();
                $this->dispatch('order.updated');

                match ($result) {
                    SyncOrderPayment::HANDLED, SyncOrderPayment::ALREADY_PAID => Notification::make()
                        ->title("Pembayaran diselaraskan dari {$provider}.")
                        ->success()
                        ->send(),
                    SyncOrderPayment::NO_PAYMENT => Notification::make()
                        ->title("Tidak ada referensi pembayaran {$provider}.")
                        ->body("Jangan tandai lunas manual. Tunggu pembayaran atau webhook {$provider}.")
                        ->danger()
                        ->send(),
                    default => Notification::make()
                        ->title("{$provider} belum menandai pembayaran lunas.")
                        ->body("Status toko tidak diubah. Cek ulang di {$provider}.")
                        ->warning()
                        ->send(),
                };
            });
    }

    private static function paidByHand(Order $order): bool
    {
        return resolve(PaymentActions::class)->driverCode($order) === 'manual';
    }

    public function markCompleteAction(): Action
    {
        $action = parent::markCompleteAction()->authorize('manage-order-fulfillment');

        if (! $this->hasProviderShipments()) {
            return $action->visible(
                fn (): bool => $this->order->isProcessing()
                    && OrderRefunds::holdsMoney($this->order)
                    && ! $this->hasOnlyCancelledShipmentsWithoutManualLabel(),
            );
        }

        return $action
            ->visible(fn (): bool => $this->order->isProcessing()
                && OrderRefunds::holdsMoney($this->order)
                && $this->allShipmentsDelivered())
            ->action(function (): void {
                if (! $this->allShipmentsDelivered()) {
                    Notification::make()
                        ->title('Pesanan belum selesai di penyedia pengiriman.')
                        ->body('Selesai hanya setelah resi berstatus delivered / customer konfirmasi diterima.')
                        ->danger()
                        ->send();

                    return;
                }

                $this->order->update(['status' => OrderStatus::Completed]);
                $this->order->refresh();
                $this->dispatch('order.updated');
                event(new OrderCompleted($this->order));

                Notification::make()
                    ->title('Pesanan diselesaikan setelah kurir menandai terkirim.')
                    ->success()
                    ->send();
            });
    }

    /**
     * Every staff cancel, manual / COD included, goes through the
     * provider-neutral CancelOrderWithProviders: it voids an unpaid payment,
     * releases the reserved stock once, closes shipments, notifies the
     * customer and fires OrderCancelled. Shopper's own action only flips
     * the status, so its label, visibility and authorization are kept.
     */
    public function cancelOrderAction(): Action
    {
        $onTheRoad = resolve(ParcelHandover::class)->onTheRoad($this->order);

        return parent::cancelOrderAction()
            ->authorize('orders-cancel')
            ->requiresConfirmation()
            ->modalDescription($onTheRoad
                ? 'Paket pesanan ini sudah dibawa kurir. Pembatalan tidak menghentikan paketnya: pelanggan tetap bisa menerima barang yang uangnya Anda kembalikan.'
                : null)
            ->schema([
                Checkbox::make('parcel_with_courier')
                    ->label('Paket hilang atau sudah diminta kembali ke kurir')
                    ->visible($onTheRoad)
                    ->accepted()
                    ->validationMessages(['accepted' => 'Paket masih di kurir. Pastikan paketnya hilang atau dikembalikan ke toko sebelum membatalkan.']),
                TextInput::make('reason')
                    ->label('Alasan Pembatalan')
                    ->placeholder(self::CANCEL_REASON),
            ])
            ->action(function (array $data): void {
                $reason = filled($data['reason'] ?? null)
                    ? trim((string) $data['reason'])
                    : self::CANCEL_REASON;
                $actor = Auth::user() instanceof User ? Auth::user() : null;

                try {
                    resolve(CancelOrderWithProviders::class)->handle(
                        order: $this->order,
                        throughPaymentProvider: true,
                        reason: $reason,
                        actor: $actor,
                    );
                } catch (Throwable $e) {
                    report($e);

                    Notification::make()
                        ->title('Gagal membatalkan pesanan.')
                        ->body($e->getMessage())
                        ->danger()
                        ->send();

                    return;
                }

                $this->order->refresh();
                $this->dispatch('order.updated');
                $leftToDo = $this->leftToDoAfterCancel();

                Notification::make()
                    ->title(__('shopper::pages/orders.notifications.cancelled'))
                    ->body($leftToDo === [] ? null : implode(' ', $leftToDo))
                    ->success()
                    ->send();
            });
    }

    /**
     * What the cancel did not settle yet: money to pay back, a parcel its
     * provider still holds, a VA or QR that still takes money.
     *
     * @return list<string>
     */
    private function leftToDoAfterCancel(): array
    {
        $owed = OrderRefunds::owed($this->order);
        $chargeUntil = resolve(PaymentActions::class)->openChargeUntil($this->order);
        $parcelStillBooked = ParcelHandover::live(
            OrderShipment::query()->where('order_id', $this->order->id)->get(),
        )->contains(static fn (OrderShipment $parcel): bool => $parcel->isBooked());

        return array_values(array_filter([
            $parcelStillBooked
                ? 'Paketnya belum batal di kurir atau penyedia pengiriman. Cek catatan pesanan sebelum barangnya masuk stok lagi.'
                : null,
            $chargeUntil !== null
                ? 'Kode bayarnya masih bisa menerima uang sampai '.$chargeUntil->translatedFormat('j M Y H:i').'.'
                : null,
            $owed > 0
                ? 'Kembalikan '.shopper_money_format($owed, (string) $this->order->currency_code).' ke pelanggan, lalu catat di Buku Besar Refund.'
                : null,
        ]));
    }

    public function capturePaymentAction(): Action
    {
        $action = parent::capturePaymentAction()->authorize('orders-mark-paid');

        // The provider captures; Shopper must not record a second capture.
        if (resolve(PaymentActions::class)->reconciler($this->order) !== null) {
            return $action->visible(false);
        }

        return $action;
    }

    public function archiveAction(): Action
    {
        $action = parent::archiveAction()->authorize('orders-cancel');

        if (! $this->cancelsWithProviders()) {
            // Archiving ends an unpaid order for good: while it could still be
            // cancelled and nothing left the warehouse, cancel it through the
            // same path as a staff cancel first (stock back once, payment
            // voided, shipments closed, customer told), then archive it. A
            // shipped or delivered order (e.g. COD cash not yet marked paid)
            // is only archived, as Shopper does.
            return $action->before(function () use ($action): void {
                $cancel = resolve(CancelOrderWithProviders::class);

                if ($this->order->status !== OrderStatus::Cancelled
                    && $this->order->canBeCancelled()
                    && ! $cancel->hasShipped($this->order)) {
                    try {
                        $cancel->handle($this->order, actor: Auth::user() instanceof User ? Auth::user() : null);
                    } catch (Throwable $e) {
                        report($e);

                        Notification::make()
                            ->title('Gagal membatalkan pesanan.')
                            ->body($e->getMessage())
                            ->danger()
                            ->send();

                        $action->halt();
                    }
                }

                $this->order->refresh();
            });
        }

        return $action
            ->visible(false)
            ->action(function (): void {
                Notification::make()
                    ->title('Jangan arsip lewat Shopper.')
                    ->body('Batalkan pesanan agar pembayaran/pengiriman di penyedia ikut ditutup.')
                    ->danger()
                    ->send();
            });
    }

    /** The page's own copy of Shopper's: only actions that apply are drawn, on a phone too. */
    public function render(): View
    {
        // mount() asked only on the first load: an update replays the page's snapshot.
        abort_unless(Auth::user()?->isAdmin() || Gate::allows('read_orders'), 403);

        $page = parent::render();
        $moreActions = [
            $this->startProcessingAction,
            $this->markPaidAction,
            $this->markCompleteAction,
            $this->cancelOrderAction,
        ];

        return view('livewire.shopper.pages.order-detail', [
            ...$page->getData(),
            'moreActions' => array_values(array_filter($moreActions, static fn (Action $action): bool => $action->isVisible())),
        ])->title(__('shopper::pages/orders.show_title', ['number' => $this->order->number]));
    }

    private function paymentProviderName(): string
    {
        return resolve(PaymentActions::class)->driver($this->order)?->name() ?? 'penyedia pembayaran';
    }

    private function hasProviderShipments(): bool
    {
        return resolve(ShippingCapabilities::class)->fulfillerForOrder($this->order) !== null;
    }

    /**
     * Cancelling must also close something at a provider: the unpaid
     * order's pending payment, or the paid order's provider shipments.
     */
    private function cancelsWithProviders(): bool
    {
        if (! OrderRefunds::tookPayment($this->order)) {
            $driver = resolve(PaymentActions::class)->driver($this->order);

            if ($driver instanceof ExpiresPayments && resolve(PaymentActions::class)->reconciler($this->order) !== null) {
                return true;
            }
        }

        return $this->hasProviderShipments();
    }

    private function allShipmentsDelivered(): bool
    {
        $allShipments = OrderShipment::query()
            ->where('order_id', $this->order->id)
            ->get();

        $shipments = $allShipments->reject(
            static fn (OrderShipment $shipment): bool => strtolower(trim((string) $shipment->status)) === NormalizeShipmentStatus::CANCELLED
                || ShipmentMetadata::isSupersededByReship($shipment, $allShipments),
        );

        if ($shipments->isEmpty()) {
            return false;
        }

        return $shipments->every(
            static fn (OrderShipment $shipment): bool => strtolower(trim((string) $shipment->status)) === NormalizeShipmentStatus::DELIVERED,
        );
    }

    private function hasOnlyCancelledShipmentsWithoutManualLabel(): bool
    {
        $shipments = OrderShipment::query()
            ->where('order_id', $this->order->id)
            ->get();

        if ($shipments->isEmpty()) {
            return false;
        }

        $hasActiveShipment = $shipments->contains(
            static fn (OrderShipment $shipment): bool => strtolower(trim((string) $shipment->status)) !== NormalizeShipmentStatus::CANCELLED,
        );

        if ($hasActiveShipment) {
            return false;
        }

        $boundShippingIds = $this->order->items()
            ->whereNotNull('order_shipping_id')
            ->pluck('order_shipping_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        if ($boundShippingIds === []) {
            return true;
        }

        $cancelledAwbs = $shipments
            ->flatMap(static fn (OrderShipment $shipment): array => [
                strtolower(trim((string) $shipment->awb)),
                strtolower(trim((string) $shipment->tracking_number)),
            ])
            ->filter(static fn (string $value): bool => $value !== '')
            ->unique()
            ->values()
            ->all();

        $hasGenuineRecoveryLabel = OrderShipping::query()
            ->where('order_id', $this->order->id)
            ->whereIn('id', $boundShippingIds)
            ->get()
            ->contains(static function (OrderShipping $shipping) use ($cancelledAwbs): bool {
                $tracking = strtolower(trim((string) $shipping->tracking_number));

                return $tracking !== '' && ! in_array($tracking, $cancelledAwbs, true);
            });

        return ! $hasGenuineRecoveryLabel;
    }
}
