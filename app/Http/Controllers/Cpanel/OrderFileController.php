<?php

declare(strict_types=1);

namespace App\Http\Controllers\Cpanel;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureCpanelIsStaffOnly;
use App\Models\OrderPaymentProof;
use App\Models\OrderReturnRequest;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Shopper\Core\Models\Order;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class OrderFileController extends Controller
{
    public function showProof(Order $order, OrderPaymentProof $proof): StreamedResponse
    {
        $this->ensureMayReadOrders();
        abort_unless((int) $proof->order_id === (int) $order->id, 404);
        abort_unless(Storage::disk($proof->disk)->exists($proof->path), 404);

        return Storage::disk($proof->disk)->response($proof->path, $proof->original_name, [
            'Content-Type' => $proof->mime_type,
        ]);
    }

    public function showReturnEvidence(Order $order, OrderReturnRequest $returnRequest, int $index): StreamedResponse
    {
        $this->ensureMayReadOrders();
        abort_unless((int) $returnRequest->order_id === (int) $order->id, 404);

        $paths = (array) $returnRequest->evidence_paths;
        $path = $paths[$index] ?? null;
        abort_unless(is_string($path) && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path);
    }

    /** The staff invoice's rule (OrderInvoiceController::staff): these files show as much of the customer. */
    private function ensureMayReadOrders(): void
    {
        $user = auth()->user();

        abort_unless(
            $user instanceof User
            && EnsureCpanelIsStaffOnly::userIsStaff($user)
            && ($user->isAdmin() || Gate::allows('read_orders')),
            403,
        );
    }
}
