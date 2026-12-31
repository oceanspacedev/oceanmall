<?php

declare(strict_types=1);

namespace App\Stock;

/** One SKU inside a bundle, as people read it. */
final readonly class BundleItem
{
    public function __construct(
        /** Morph alias: "product" or "variant". */
        public string $type,
        public int $id,
        public string $name,
        public ?string $sku,
        /** Units in one bundle. */
        public int $quantity,
    ) {}

    /** @return array{name: string, quantity: int} What a buyer reads: no internal ids */
    public function toBuyer(): array
    {
        return ['name' => $this->name, 'quantity' => $this->quantity];
    }

    /** @return array{type: string, id: int, name: string, sku: string|null, quantity: int} As an order item stores it (BundleContents::COLUMN) */
    public function toArray(): array
    {
        return ['type' => $this->type, 'id' => $this->id, 'name' => $this->name, 'sku' => $this->sku, 'quantity' => $this->quantity];
    }

    /** @param  array<string, mixed>  $stored  toArray() as read back: object keys in any order */
    public static function fromArray(array $stored): self
    {
        return new self(
            (string) ($stored['type'] ?? ''),
            (int) ($stored['id'] ?? 0),
            (string) ($stored['name'] ?? ''),
            isset($stored['sku']) ? (string) $stored['sku'] : null,
            (int) ($stored['quantity'] ?? 0),
        );
    }
}
