<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * A web page asked to change a cart the session no longer reads: a
 * cart-wide write that names another cart than the session's
 * (WebCart::shown()), or a line of another cart. The page was loaded
 * before the app ordered or replaced the cart it showed. Nothing changed;
 * the buyer is sent back to reload what the session reads now.
 */
final class CartChanged extends HttpException
{
    public function __construct()
    {
        parent::__construct(409, __('Keranjangmu berubah di perangkat atau tab lain. Muat ulang halaman untuk melihat isinya.'));
    }

    public function render(Request $request): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['message' => $this->getMessage()], 409);
        }

        Inertia::flash('toast', ['type' => 'error', 'message' => $this->getMessage()]);

        return back()->withErrors(['cart' => $this->getMessage()]);
    }
}
