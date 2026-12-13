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
use App\Support\CartOwner;
use App\Support\WebCart;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Shopper\Cart\Exceptions\InvalidDiscountException;
use Shopper\Cart\Models\Cart;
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
        $userEmail = $request->user()?->email;

        // Only the cart the page showed, checked once held (WebCart::confirmShown()).
        [$refusal, $outcome, $discount] = CartOwner::web()->write(
            static fn (?Cart $cart): array => self::applyTo($request, $cart, $code, $userEmail),
        );

        if ($refusal !== null) {
            return back()->withErrors(['code' => $refusal]);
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
        $removed = CartOwner::web()->write(static function (?Cart $cart) use ($request): bool {
            WebCart::confirmShown($request, $cart);

            if (! $cart instanceof Cart) {
                return false;
            }

            resolve(RemoveCartCoupon::class)->handle($cart);

            return true;
        });

        if ($removed) {
            $this->forgetPayment();
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'Kupon dihapus.',
        ]);

        return back();
    }

    /**
     * The coupon on the session's cart, held (CartOwner::write()). A refusal
     * ends the write (CartOwner::refuse()), so its transaction rolls back.
     *
     * @return array{0: string|null, 1: CouponOutcome|null, 2: Discount|null} The refusal to show, the outcome and the discount applied
     */
    private static function applyTo(Request $request, ?Cart $cart, string $code, ?string $userEmail): array
    {
        WebCart::confirmShown($request, $cart);

        if (! $cart instanceof Cart || $cart->lines()->doesntExist()) {
            CartOwner::refuse(['Keranjang masih kosong.', null, null]);
        }

        $discount = Discount::query()->whereRaw('lower(code) = ?', [mb_strtolower($code)])->first();

        if (! $discount instanceof Discount || ! $discount->is_active || $discount->status !== DiscountStatus::Active) {
            CartOwner::refuse(['Kode kupon tidak valid.', null, null]);
        }

        if ($discount->hasReachedLimit()) {
            CartOwner::refuse(['Kuota kupon sudah habis.', null, null]);
        }

        if ($discount->usage_limit_per_user && is_string($userEmail) && DiscountRedemption::hasActiveRedemption($discount->id, $userEmail)) {
            CartOwner::refuse(['Kupon ini hanya dapat digunakan satu kali per akun/email.', null, null]);
        }

        try {
            $outcome = resolve(ApplyCartCoupon::class)->handle($cart, $discount);
        } catch (InvalidDiscountException) {
            CartOwner::refuse(['Kode kupon tidak valid.', null, null]);
        } catch (CartGone $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);

            CartOwner::refuse(['Gagal menerapkan kupon. Coba lagi.', null, null]);
        }

        if ($outcome === CouponOutcome::Refused) {
            CartOwner::refuse(['Kupon tidak dapat digunakan untuk keranjang ini.', $outcome, null]);
        }

        return [null, $outcome, $discount];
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
