<?php

declare(strict_types=1);

namespace App\Payment\Contracts;

/**
 * A payment driver that can still read back and close payments it already
 * issued while it is not configured to sell (isConfigured() false), e.g.
 * Komerce with KOMERCE_QRISLY_QRIS_ID cleared but its QRISLY key kept.
 * Status checks, cancels and expiry use it; selling never does.
 */
interface ServicesIssuedPayments
{
    public function canServiceIssuedPayments(): bool;
}
