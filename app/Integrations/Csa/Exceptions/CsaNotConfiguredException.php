<?php

declare(strict_types=1);

namespace App\Integrations\Csa\Exceptions;

use RuntimeException;

final class CsaNotConfiguredException extends RuntimeException
{
    public static function make(string $reason = 'CSA ERP integration is not configured.'): self
    {
        return new self($reason);
    }
}
