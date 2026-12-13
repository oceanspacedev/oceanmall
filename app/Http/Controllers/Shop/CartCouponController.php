<?php

declare(strict_types=1);

namespace App\Http\Controllers\Shop;

use App\Actions\Cart\ApplyCartCoupon;
use App\Actions\Cart\CouponOutcome;
use App\Actions\Cart\RemoveCartCoupon;
use App\CheckoutSession;
use App\Http\Controllers\Controller;
use App\Models\DiscountRedemption;
use App\Payment\ConfirmFirstAttempts;
use App\Support\CartGone;
use App\Support\WebCart;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Shopper\Cart\Exceptions\InvalidDiscountException;
use Shopper\Core\Enum\DiscountStatus;
use Shopper\Core\Models\Discount;
use Throwable;

final class CartCouponController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:50'],
        ]);

        $code = strtoupper(trim($data['code']));
        // Only the cart the page showed (WebCart::shown()).
        $cart = resolve(WebCart::class)->shown($request);

        if (! $cart || $cart->lines->isEmpty()) {
            return back()->withErrors(['code' => 'Keranjang masih kosong.']);
        }

        $discount = Discount::query()->whereRaw('lower(code) = ?', [mb_strtolower($code)])->first();

        if (! $discount instanceof Discount || ! $discount->is_active || $discount->status !== DiscountStatus::Active) {
            return back()->withErrors(['code' => 'Kode kupon tidak valid.']);
        }

        if ($discount->hasReachedLimit()) {
            return back()->withErrors(['code' => 'Kuota kupon sudah habis.']);
        }

        $userEmail = $request->user()?->email;
        if ($discount->usage_limit_per_user && is_string($userEmail) && DiscountRedemption::hasActiveRedemption($discount->id, $userEmail)) {
            return back()->withErrors(['code' => 'Kupon ini hanya dapat digunakan satu kali per akun/email.']);
        }

        try {
            $outcome = resolve(ApplyCartCoupon::class)->handle($cart, $discount);
        } catch (InvalidDiscountException) {
            return back()->withErrors(['code' => 'Kode kupon tidak valid.']);
        } catch (CartGone $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);

            return back()->withErrors(['code' => 'Gagal menerapkan kupon. Coba lagi.']);
        }

        if ($outcome === CouponOutcome::Refused) {
            return back()->withErrors(['code' => 'Kupon tidak dapat digunakan untuk keranjang ini.']);
        }

        // ApplyCartCoupon voided the delivery with the new discount; the
        // same coupon for the same discount keeps the whole checkout.
        if ($outcome === CouponOutcome::Applied) {
            $this->forgetPayment();
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "Kupon {$discount->code} diterapkan.",
        ]);

        return back();
    }

    public function destroy(Request $request): RedirectResponse
    {
        $cart = resolve(WebCart::class)->shown($request);

        if ($cart) {
            resolve(RemoveCartCoupon::class)->handle($cart);
            $this->forgetPayment();
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'Kupon dihapus.',
        ]);

        return back();
    }

    /**
     * The coupon changed what the cart costs: the payment picked (or a card
     * form prepared) for the old total is void, as the delivery is, which
     * the coupon actions void with the coupon. The address stays.
     */
    private function forgetPayment(): void
    {
        ConfirmFirstAttempts::dropForm();
        session()->forget(CheckoutSession::PAYMENT);
    }
}
