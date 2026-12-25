<?php

declare(strict_types=1);

namespace App\Payment\Contracts;

/**
 * A payment driver whose provider offers no way to withdraw an issued
 * charge: the VA or QR of a cancelled order still takes money until it
 * expires. The buyer is told not to pay it (PaymentActions::openChargeUntil());
 * money that lands anyway becomes a payment dispute for staff.
 */
interface CannotWithdrawCharges {}
