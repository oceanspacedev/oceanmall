<?php

declare(strict_types=1);

namespace App\Support;

use RuntimeException;

/**
 * A CartOwner::write() callback's refusal (CartOwner::refuse()): it carries
 * the refusal's answer out of the transaction it rolled back. It never
 * leaves CartOwner::write().
 */
final class CartWriteRefused extends RuntimeException
{
    public function __construct(public readonly mixed $answer)
    {
        parent::__construct('The cart write was refused.');
    }
}
