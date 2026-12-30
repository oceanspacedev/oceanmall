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
}
