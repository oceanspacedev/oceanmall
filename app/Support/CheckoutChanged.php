<?php

declare(strict_types=1);

namespace App\Support;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The checkout a submit confirmed (CartCheckout::version()) is no longer
 * the one stored, found once its cart is held. The transaction it was
 * thrown in rolls back: nothing changed.
 */
final class CheckoutChanged extends HttpException
{
    public function __construct()
    {
        parent::__construct(422, __('Data checkout berubah. Periksa lagi isi keranjang, alamat, dan opsi pengiriman.'));
    }
}
