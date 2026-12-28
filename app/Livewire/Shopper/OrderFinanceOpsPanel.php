<?php

declare(strict_types=1);

namespace App\Livewire\Shopper;

use App\Actions\Cpanel\DismissPaymentDispute;
use App\Actions\Cpanel\ProcessReturnRequest;
use App\Actions\Cpanel\ResolveDisputeWithRefund;
use App\Actions\Cpanel\VerifyPaymentProof;
use App\Actions\Orders\RecordOrderRefund;
use App\Livewire\Shopper\Forms\MoneyInput;
use App\Models\OrderPaymentProof;
use App\Models\OrderReturnRequest;
use App\Models\PaymentDispute;
use App\Models\User;
use App\Support\OrderRefunds;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use RuntimeException;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderRefund;
use Throwable;

final class OrderFinanceOpsPanel extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    #[Locked]
    public Order $order;

    /** As staff typed it. A type that allows int makes Livewire read "50.000" as 50. */
    public ?string $refundAmount = null;

    public string $refundMethod = 'manual_bank_transfer';

    public string $refundReason = '';

    public string $refundReference = '';

    public string $proofBankRef = '';

    public string $proofRejectReason = '';

    /** @var array<int, int|string|null> staff-entered refund per dispute that names no amount in the order's currency */
    public array $disputeRefundAmounts = [];

    /** @var array<int, string|null> what staff tell the buyer, per return they refuse */
    public array $returnRejectReasons = [];

    public function mount(Order $order): void
    {
        $this->order = $order;
        $this->refundAmount = $this->refundable();
    }

    #[On('order.updated')]
    public function refreshPanel(): void
    {
        $this->order->refresh();
        $this->refundAmount = $this->refundable();
    }

    public function approveProof(int $proofId): void
    {
        $actor = $this->actor();
        abort_unless($actor->isAdmin() || Gate::allows('orders-mark-paid'), 403);

        $proof = OrderPaymentProof::query()->where('order_id', $this->order->id)->findOrFail($proofId);

        try {
            resolve(VerifyPaymentProof::class)->approve(
                proof: $proof,
                actor: $actor,
                verifiedAmount: $proof->transfer_amount ?? (int) $this->order->price_amount,
                bankReference: $this->proofBankRef,
            );
            $this->proofBankRef = '';
            $this->order->refresh();
            $this->dispatch('order.updated');

            Notification::make()->title('Bukti transfer disetujui & order ditandai lunas.')->success()->send();
        } catch (Throwable $e) {
            Notification::make()->title('Bukti transfer belum disetujui.')->body($e->getMessage())->danger()->send();
        }
    }

    public function rejectProof(int $proofId): void
    {
        $actor = $this->actor();
        abort_unless($actor->isAdmin() || Gate::allows('orders-mark-paid'), 403);

        // The buyer reads the reason: none is no refusal.
        if (trim($this->proofRejectReason) === '') {
            Notification::make()->title('Tulis alasan penolakan.')->body('Pembeli membaca alasan ini.')->danger()->send();

            return;
        }

        $proof = OrderPaymentProof::query()->where('order_id', $this->order->id)->findOrFail($proofId);
        resolve(VerifyPaymentProof::class)->reject($proof, $actor, mb_substr(trim($this->proofRejectReason), 0, 500));
        $this->proofRejectReason = '';
        $this->dispatch('order.updated');

        Notification::make()->title('Bukti transfer ditolak.')->warning()->send();
    }

    public function refundForm(Schema $schema): Schema
    {
        return $schema
            ->components([
                Grid::make(['default' => 1, 'sm' => 3])
                    ->schema([
                        MoneyInput::make('refundAmount')
                            ->currency((string) $this->order->currency_code)
                            ->label('Nominal Refund')
                            ->minValue(1)
                            ->required()
                            ->prefix((string) $this->order->currency_code),
                        Select::make('refundMethod')
                            ->label('Metode Refund')
                            ->options([
                                'manual_bank_transfer' => 'Transfer Bank Manual',
                                'gateway' => 'Lewat penyedia pembayaran (jika didukung)',
                            ])
                            ->native(false)
                            ->selectablePlaceholder(false)
                            ->required(),
                        TextInput::make('refundReference')
                            ->label('Referensi Transfer')
                            ->placeholder('Nomor referensi transfer')
                            ->maxLength(120),
                    ]),
                TextInput::make('refundReason')
                    ->label('Alasan Refund')
                    ->placeholder('Alasan wajib refund')
                    ->required()
                    ->minLength(3)
                    ->maxLength(500),
            ]);
    }

    public function recordRefund(): void
    {
        $actor = $this->actor();
        abort_unless($actor->isAdmin() || Gate::allows('orders-refund'), 403);

        $currency = (string) $this->order->currency_code;
        $this->refundAmount = MoneyInput::read($this->refundAmount, $currency);
        $validated = $this->validate([
            'refundAmount' => ['required', 'numeric', 'min:'.MoneyInput::fromMinor(1, $currency), MoneyInput::amountRule($currency)],
            'refundMethod' => ['required', 'string', 'in:manual_bank_transfer,gateway'],
            'refundReason' => ['required', 'string', 'min:3', 'max:500'],
            'refundReference' => ['nullable', 'string', 'max:120'],
        ], ['refundAmount.regex' => MoneyInput::ruleMessage($currency)]);

        try {
            resolve(RecordOrderRefund::class)->handle(
                order: $this->order,
                amount: (int) MoneyInput::toMinor($validated['refundAmount'], $currency),
                reason: (string) $validated['refundReason'],
                actor: $actor,
                method: (string) $validated['refundMethod'],
                reference: $validated['refundReference'] ?: null,
            );
            $this->refundReason = '';
            $this->refundReference = '';
            $this->refreshPanel();
            $this->dispatch('order.updated');

            Notification::make()->title('Refund berhasil dicatat ke buku besar.')->success()->send();
        } catch (Throwable $e) {
            Notification::make()->title('Gagal memproses refund.')->body($e->getMessage())->danger()->send();
        }
    }

    public function approveReturn(int $returnId): void
    {
        $actor = $this->actor();
        abort_unless($actor->isAdmin() || Gate::allows('orders-refund'), 403);

        $returnRequest = OrderReturnRequest::query()->where('order_id', $this->order->id)->findOrFail($returnId);

        try {
            resolve(ProcessReturnRequest::class)->approve($returnRequest, $actor);
        } catch (RuntimeException $e) {
            $this->returnRefused($e);

            return;
        }

        $this->dispatch('order.updated');
        Notification::make()->title('Pengajuan retur disetujui.')->success()->send();
    }

    public function restockReturn(int $returnId): void
    {
        $actor = $this->actor();
        abort_unless($actor->isAdmin() || Gate::allows('manage-order-fulfillment'), 403);

        $returnRequest = OrderReturnRequest::query()->where('order_id', $this->order->id)->findOrFail($returnId);

        // Back to the warehouses that shipped the units; when that is
        // ambiguous, staff choose one on the Returns page.
        try {
            resolve(ProcessReturnRequest::class)->restock($returnRequest, $actor);
        } catch (RuntimeException $e) {
            $this->returnRefused($e);

            return;
        }

        $this->dispatch('order.updated');
        Notification::make()->title('Stok retur berhasil dikembalikan ke gudang.')->success()->send();
    }

    public function rejectReturn(int $returnId): void
    {
        $actor = $this->actor();
        abort_unless($actor->isAdmin() || Gate::allows('orders-refund'), 403);

        // The buyer reads the reason: none is no refusal.
        $reason = trim((string) ($this->returnRejectReasons[$returnId] ?? ''));

        if ($reason === '') {
            Notification::make()->title('Tulis alasan penolakan.')->body('Pembeli membaca alasan ini.')->danger()->send();

            return;
        }

        $returnRequest = OrderReturnRequest::query()->where('order_id', $this->order->id)->findOrFail($returnId);

        try {
            resolve(ProcessReturnRequest::class)->reject($returnRequest, $actor, mb_substr($reason, 0, 500));
        } catch (RuntimeException $e) {
            $this->returnRefused($e);

            return;
        }

        unset($this->returnRejectReasons[$returnId]);

        $this->dispatch('order.updated');
        Notification::make()->title('Pengajuan retur ditolak.')->warning()->send();
    }

    public function resolveDisputeRefund(int $disputeId): void
    {
        $actor = $this->actor();
        abort_unless($actor->isAdmin() || Gate::allows('orders-refund'), 403);

        $dispute = PaymentDispute::query()->where('order_id', $this->order->id)->findOrFail($disputeId);
        $enteredAmount = null;

        if ($dispute->status === PaymentDispute::STATUS_OPEN && $dispute->refundAmount() === null) {
            $key = 'disputeRefundAmounts.'.$dispute->id;
            $currency = (string) $this->order->currency_code;
            $this->disputeRefundAmounts[$dispute->id] = MoneyInput::read($this->disputeRefundAmounts[$dispute->id] ?? null, $currency);
            $this->validate(
                [$key => ['required', 'numeric', 'min:'.MoneyInput::fromMinor(1, $currency), 'max:'.MoneyInput::fromMinor(RecordOrderRefund::MAX_AMOUNT, $currency), MoneyInput::amountRule($currency)]],
                [$key.'.regex' => MoneyInput::ruleMessage($currency)],
                [$key => 'nominal refund'],
            );
            $enteredAmount = MoneyInput::toMinor($this->disputeRefundAmounts[$dispute->id], $currency);
        }

        $refund = resolve(ResolveDisputeWithRefund::class)->handle(
            $dispute,
            $actor,
            $enteredAmount,
            'dispute-'.$dispute->id,
            'Diselesaikan dengan pencatatan refund.',
        );

        $this->dispatch('order.updated');

        if ($refund === null) {
            Notification::make()->title('Sengketa sudah diselesaikan sebelumnya.')->warning()->send();

            return;
        }

        Notification::make()->title('Sengketa diselesaikan & refund tercatat.')->success()->send();
    }

    public function dismissDispute(int $disputeId): void
    {
        $actor = $this->actor();
        abort_unless($actor->isAdmin() || Gate::allows('orders-refund'), 403);

        $dispute = PaymentDispute::query()->where('order_id', $this->order->id)->findOrFail($disputeId);
        $dismissed = resolve(DismissPaymentDispute::class)->handle($dispute, $actor, 'Ditutup oleh staf.');

        $this->dispatch('order.updated');

        if (! $dismissed) {
            Notification::make()->title('Sengketa sudah diselesaikan sebelumnya.')->warning()->send();

            return;
        }

        Notification::make()->title('Sengketa ditutup.')->success()->send();
    }

    public function render(): View
    {
        $actor = $this->actor();
        abort_unless($actor->isAdmin() || Gate::allows('read_orders') || Gate::allows('browse_orders'), 403);

        return view('shopper.livewire.order-finance-ops-panel', [
            'disputes' => PaymentDispute::query()->where('order_id', $this->order->id)->latest('id')->get(),
            'proofs' => OrderPaymentProof::query()->where('order_id', $this->order->id)->latest('id')->get(),
            'refunds' => OrderRefund::query()->where('order_id', $this->order->id)->latest('id')->get(),
            'returns' => OrderReturnRequest::query()->where('order_id', $this->order->id)->latest('id')->get(),
            'refundedTotal' => $this->refundedTotal(),
        ]);
    }

    private function returnRefused(RuntimeException $e): void
    {
        $this->dispatch('order.updated');
        Notification::make()->title('Gagal memproses retur.')->body($e->getMessage())->danger()->send();
    }

    private function refundable(): string
    {
        return MoneyInput::fromMinor(
            max(0, (int) $this->order->price_amount - $this->refundedTotal()),
            (string) $this->order->currency_code,
        );
    }

    private function refundedTotal(): int
    {
        return OrderRefunds::of($this->order);
    }

    private function actor(): User
    {
        /** @var User $user */
        $user = Auth::user();

        return $user;
    }
}
