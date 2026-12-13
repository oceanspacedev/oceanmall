<?php

declare(strict_types=1);

namespace App\Http\Controllers\Shop;

use App\Actions\ZoneSessionManager;
use App\Http\Controllers\Controller;
use App\Support\WebCart;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class ZoneController extends Controller
{
    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'country_code' => ['required', 'string', 'size:2'],
        ]);

        // Moves only the cart the page showed (its shop.cart_id, null when it
        // showed none): a page still showing a cart the app ordered since
        // neither moves the next cart nor changes the session's zone.
        $cart = resolve(WebCart::class)->shown($request);

        ZoneSessionManager::setSessionForCountryCode($data['country_code'], $cart);

        return back();
    }
}
