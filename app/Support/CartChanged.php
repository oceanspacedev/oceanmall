<?php

declare(strict_types=1);

namespace App\Support;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Shopper\Cart\Models\Cart;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * A web page asked to change a cart the session no longer reads: a
 * cart-wide write that names another cart than the session's, or none
 * (WebCart::shown()), or a line of another cart; or the app named another
 * cart than the account's open one. The page was loaded
 * before the app ordered or replaced the cart it showed. Nothing changed;
 * the buyer is sent back to reload what the session reads now.
 */
final class CartChanged extends HttpException
{
    public function __construct(?string $message = null)
    {
        parent::__construct(409, $message ?? __('Keranjangmu berubah di perangkat atau tab lain. Muat ulang halaman untuk melihat isinya.'));
    }

    /**
     * A page that names no cart (loaded before writes named one): it is
     * reloaded, never acted on.
     */
    public static function outdatedPage(): self
    {
        return new self(__('Halaman ini perlu dimuat ulang sebelum mengubah keranjang. Muat ulang halaman lalu coba lagi.'));
    }

    /**
     * A web guest's write reached the browser session's cart key after the
     * session ended (a sign-in in another tab, mostly: BrowserSession):
     * nothing was written, and the browser's next request comes with the
     * session it holds now.
     */
    public static function sessionEnded(): self
    {
        return new self(__('Sesi belanjamu baru saja berganti di tab lain, misalnya karena masuk akun. Coba lagi.'));
    }

    /**
     * An app screen's address write (save or pick the shipping address)
     * names the cart it showed as `cart_id` (null when it showed none):
     * another cart than $cart is refused, and so is a cart with lines when
     * the screen showed none (ShownCart::names()). App builds released
     * before it send none and act on the account's open cart, as before.
     *
     * @throws self
     */
    public static function unlessShownBy(Request $request, ?Cart $cart): void
    {
        if (! $request->exists('cart_id')) {
            return;
        }

        $id = $request->input('cart_id');

        if (! ShownCart::names($id === null || $id === '' ? null : (int) $id, $cart)) {
            throw new self;
        }
    }

    /**
     * unlessShownBy() for an address writer to run again once it holds the
     * cart (CartCheckout::holdOpen()): a line added while the write waited
     * makes a cart the screen showed empty one it never showed. Null for
     * app builds released before `cart_id`.
     *
     * @return (Closure(Cart): void)|null
     */
    public static function heldCheck(Request $request): ?Closure
    {
        if (! $request->exists('cart_id')) {
            return null;
        }

        return static function (Cart $cart) use ($request): void {
            self::unlessShownBy($request, $cart);
        };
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
