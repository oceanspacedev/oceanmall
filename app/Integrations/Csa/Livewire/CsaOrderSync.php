<?php

declare(strict_types=1);

namespace App\Integrations\Csa\Livewire;

use App\Integrations\Csa\Actions\CancelOrderInCsa;
use App\Integrations\Csa\Actions\SyncOrderToCsa;
use App\Integrations\Csa\Actions\SyncReturnToCsa;
use App\Integrations\Csa\Csa;
use App\Integrations\Csa\Models\CsaSyncRecord;
use App\Integrations\Csa\Support\CsaPayloadBuilder;
use App\Integrations\Csa\Support\CsaSettings;
use App\Models\OrderReturnRequest;
use App\Support\OrderRefunds;
use Filament\Notifications\Notification;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Models\Order;
use Throwable;

final class CsaOrderSync extends Component
{
    #[Locked]
    public Order $order;

    public ?string $errorMessage = null;

    public ?string $successMessage = null;

    public bool $showPayload = false;

    public function mount(Order $order): void
    {
        $this->order = $order;
    }

    public function syncNow(SyncOrderToCsa $action): void
    {
        Gate::authorize('manage-order-fulfillment', $this->order);

        $this->errorMessage = null;
        $this->successMessage = null;

        try {
            $record = $action->handle($this->order, forceWhenDisabled: true);
            $doc = $record->csa_document_number ?: '-';
            $this->successMessage = "Berhasil dikirim ke CSA ({$record->api_type} · Dokumen: {$doc}).";

            Notification::make()
                ->title($this->successMessage)
                ->success()
                ->send();
        } catch (Throwable $e) {
            $this->errorMessage = $e->getMessage();

            Notification::make()
                ->title('Gagal mengirim ke CSA')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    public function syncReturn(int $returnRequestId, SyncReturnToCsa $action): void
    {
        Gate::authorize('manage-order-fulfillment', $this->order);

        $this->errorMessage = null;
        $this->successMessage = null;

        try {
            $returnRequest = OrderReturnRequest::query()
                ->where('order_id', $this->order->id)
                ->findOrFail($returnRequestId);

            $record = $action->handle($returnRequest, forceWhenDisabled: true);
            $doc = $record->csa_document_number ?: '-';
            $this->successMessage = "Retur RMA #{$returnRequest->id} berhasil dikirim ke CSA (Dokumen: {$doc}).";

            Notification::make()
                ->title($this->successMessage)
                ->success()
                ->send();
        } catch (Throwable $e) {
            $this->errorMessage = $e->getMessage();

            Notification::make()
                ->title("Gagal mengirim retur #{$returnRequestId} ke CSA")
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    public function cancelInCsa(CancelOrderInCsa $action): void
    {
        Gate::authorize('manage-order-fulfillment', $this->order);

        $this->errorMessage = null;
        $this->successMessage = null;

        try {
            $record = $action->handle($this->order);
            if ($record instanceof CsaSyncRecord && $record->isCancelled()) {
                $this->successMessage = "Dokumen CSA ({$record->csa_document_number}) berhasil dibatalkan.";

                Notification::make()
                    ->title($this->successMessage)
                    ->success()
                    ->send();
            } else {
                $this->errorMessage = 'Tidak ada dokumen CSA aktif yang dapat dibatalkan.';
            }
        } catch (Throwable $e) {
            $this->errorMessage = $e->getMessage();

            Notification::make()
                ->title('Gagal membatalkan di CSA')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    public function togglePayload(): void
    {
        $this->showPayload = ! $this->showPayload;
    }

    public function render(CsaSettings $settings, CsaPayloadBuilder $builder): View
    {
        // The order page asked only on its first load: an update replays this panel's snapshot.
        abort_unless(Auth::user()?->isAdmin() || Gate::allows('read_orders'), 403);

        $record = Schema::hasTable('csa_sync_records')
            ? CsaSyncRecord::query()
                ->where('order_id', $this->order->id)
                ->where('document_kind', CsaSyncRecord::KIND_SALE)
                ->first()
            : null;

        $returnRecords = Schema::hasTable('csa_sync_records')
            ? CsaSyncRecord::query()
                ->where('order_id', $this->order->id)
                ->where('document_kind', '!=', CsaSyncRecord::KIND_SALE)
                ->get()
                ->keyBy('document_kind')
            : collect();

        $eligibleReturns = Schema::hasTable('order_return_requests')
            ? OrderReturnRequest::query()
                ->where('order_id', $this->order->id)
                ->whereIn('status', [
                    OrderReturnRequest::STATUS_APPROVED,
                    OrderReturnRequest::STATUS_RESTOCKED,
                    OrderReturnRequest::STATUS_REFUNDED,
                ])
                ->orderBy('id')
                ->get()
            : collect();

        $payloadPreview = null;
        $payloadPreviewError = null;

        if ($this->showPayload) {
            if ($record?->request_payload) {
                $payloadPreview = json_encode($record->request_payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            } else {
                try {
                    $built = $builder->buildAddPayload($this->order);
                    $payloadPreview = json_encode($built, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                } catch (Throwable $e) {
                    $payloadPreviewError = $e->getMessage();
                }
            }
        }

        $splitWarehouses = $builder->splitWarehouseCodes($this->order);
        $canManage = Gate::allows('manage-order-fulfillment', $this->order);
        $isPaid = OrderRefunds::holdsMoney($this->order);
        $isCancelled = $this->order->status === OrderStatus::Cancelled;
        $canPush = $canManage
            && Csa::configured()
            && ! $isCancelled
            && ($record === null || $record->canPush());
        $canCancel = $canManage
            && Csa::configured()
            && $record instanceof CsaSyncRecord
            && $record->canCancel();

        return view('csa::livewire.order-sync', [
            'record' => $record,
            'returnRecords' => $returnRecords,
            'eligibleReturns' => $eligibleReturns,
            'splitWarehouses' => $splitWarehouses,
            'configured' => Csa::configured(),
            'enabled' => Csa::enabled(),
            'apiType' => $record?->api_type ?? $settings->apiType(),
            'isPaid' => $isPaid,
            'canManage' => $canManage,
            'canPush' => $canPush,
            'canCancel' => $canCancel,
            'payloadPreview' => $payloadPreview,
            'payloadPreviewError' => $payloadPreviewError,
        ]);
    }
}
