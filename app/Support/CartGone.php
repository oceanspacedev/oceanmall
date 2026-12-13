<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The cart a write waited for was deleted meanwhile (the account deleted
 * on another device, the nightly prune): CartLock::hold() found no row; or
 * it was ordered meanwhile (ordered()). Nothing was written. The app gets
 * 409; the web goes back to the cart page, which shows the cart the session
 * reads now.
 *
 * A 409 HttpException, so place order (web, app, a card's return) shows
 * this message where it shows its other refusals.
 */
final class CartGone extends HttpException
{
    public function __construct(?string $message = null)
    {
        parent::__construct(409, $message ?? __('Keranjangmu sudah tidak ada. Sesi belanjamu mungkin sudah berakhir: muat ulang halaman.'));
    }

    /**
     * The cart became an order while the write waited for it: nothing was
     * written, as for a deleted cart.
     */
    public static function ordered(): self
    {
        return new self(__('Keranjang ini sudah menjadi pesanan. Muat ulang halaman untuk melihat keranjangmu.'));
    }

    public function render(Request $request): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['message' => $this->getMessage()], 409);
        }

        Inertia::flash('toast', ['type' => 'error', 'message' => $this->getMessage()]);

        return redirect()->route('shop.cart')->withErrors(['cart' => $this->getMessage()]);
    }
}
