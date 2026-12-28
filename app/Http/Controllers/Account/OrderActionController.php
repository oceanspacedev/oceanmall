<?php

declare(strict_types=1);

namespace App\Http\Controllers\Account;

use App\Actions\Account\CancelCustomerOrder;
use App\Actions\Account\SubmitReturnRequest;
use App\Actions\Account\UploadPaymentProof;
use App\Http\Controllers\Controller;
use App\Models\OrderPaymentProof;
use App\Models\OrderReturnRequest;
use App\Models\User;
use App\Support\StorageDisk;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Shopper\Core\Models\Order;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class OrderActionController extends Controller
{
    public function cancel(Request $request, Order $order, CancelCustomerOrder $action): RedirectResponse
    {
        abort_unless((int) $order->customer_id === (int) auth()->id(), 404);

        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $action->handle($order, $user, $data['reason'] ?? null);

        return back()->with('success', 'Pesanan berhasil dibatalkan dan stok/kupon telah dikembalikan.');
    }

    public function storeReturn(Request $request, Order $order, SubmitReturnRequest $action): RedirectResponse
    {
        abort_unless((int) $order->customer_id === (int) auth()->id(), 404);

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:64'],
            'description' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.order_item_id' => ['required', 'integer'],
            'items.*.qty' => ['required', 'integer', 'min:1'],
            'evidence' => ['nullable', 'array', 'max:5'],
            'evidence.*' => ['file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $action->handle(
            order: $order,
            customer: $user,
            reason: (string) $data['reason'],
            description: $data['description'] ?? null,
            requestedItems: $data['items'],
            evidenceFiles: $request->file('evidence', []),
        );

        return back()->with('success', 'Pengajuan retur berhasil dikirim dan menunggu tinjauan CS.');
    }

    public function uploadProof(Request $request, Order $order, UploadPaymentProof $action): RedirectResponse
    {
        abort_unless((int) $order->customer_id === (int) auth()->id(), 404);

        $data = $request->validate([
            'proof' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'sender_name' => ['nullable', 'string', 'max:120'],
            'sender_bank' => ['nullable', 'string', 'max:80'],
            'transfer_amount' => ['nullable', 'integer', 'min:1', 'max:'.UploadPaymentProof::MAX_TRANSFER_AMOUNT],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $action->handle(
            order: $order,
            customer: $user,
            file: $request->file('proof'),
            senderName: $data['sender_name'] ?? null,
            senderBank: $data['sender_bank'] ?? null,
            transferAmount: isset($data['transfer_amount']) ? (int) $data['transfer_amount'] : null,
            notes: $data['notes'] ?? null,
        );

        return back()->with('success', 'Bukti transfer berhasil diunggah dan menunggu verifikasi Finance.');
    }

    public function showProof(Order $order, int $proof): StreamedResponse
    {
        abort_unless((int) $order->customer_id === (int) auth()->id(), 404);

        // Looked up within the order: another order's proof and a missing one answer alike.
        $proof = OrderPaymentProof::query()->where('order_id', $order->id)->whereKey($proof)->first() ?? abort(404);

        return StorageDisk::streamPrivate($proof->disk, $proof->path, $proof->original_name, [
            'Content-Type' => $proof->mime_type,
        ]);
    }

    public function showReturnEvidence(Order $order, int $returnRequest, int $index): StreamedResponse
    {
        abort_unless((int) $order->customer_id === (int) auth()->id(), 404);

        $returnRequest = OrderReturnRequest::query()->where('order_id', $order->id)->whereKey($returnRequest)->first() ?? abort(404);

        $paths = (array) $returnRequest->evidence_paths;
        $path = $paths[$index] ?? null;
        abort_unless(is_string($path), 404);

        return StorageDisk::streamPrivate($returnRequest->evidenceDisk(), $path);
    }
}
