<?php

declare(strict_types=1);

namespace App\DTO;

final readonly class ShipmentDraft
{
    /**
     * @param  list<array{purchasable_type: string, purchasable_id: int, qty: int}>  $lines
     */
    public function __construct(
        public int $inventory_id,
        public array $lines,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromArray(array $payload): self
    {
        return new self(
            (int) data_get($payload, 'inventory_id'),
            collect(data_get($payload, 'lines', []))
                ->map(static fn (mixed $line): array => [
                    'purchasable_type' => (string) data_get($line, 'purchasable_type'),
                    'purchasable_id' => (int) data_get($line, 'purchasable_id'),
                    'qty' => (int) (data_get($line, 'qty') ?? data_get($line, 'quantity', 0)),
                ])
                ->values()
                ->all(),
        );
    }
}
