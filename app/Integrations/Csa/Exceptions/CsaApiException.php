<?php

declare(strict_types=1);

namespace App\Integrations\Csa\Exceptions;

use RuntimeException;
use Throwable;

final class CsaApiException extends RuntimeException
{
    /**
     * @param  array<string, mixed>|null  $responsePayload
     */
    public function __construct(
        string $message,
        public readonly ?int $httpStatus = null,
        public readonly ?array $responsePayload = null,
        public readonly bool $retryable = false,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $httpStatus ?? 0, $previous);
    }

    public function isDuplicateReference(): bool
    {
        return preg_match(
            '/(sudah\s+(pernah\s+)?tercatat|sudah\s+ada|already\s+exist|duplicate|duplikat)/i',
            $this->getMessage(),
        ) === 1;
    }
}
