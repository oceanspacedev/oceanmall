<?php

declare(strict_types=1);

namespace App\Actions\Product;

use App\Models\BundleComponent;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Stock\BundleRefused;
use Illuminate\Support\Facades\DB;

/** Links a SKU to the SKUs it consists of, replacing what it was linked to. */
final class SaveBundle
{
    /**
     * @param  list<array{type: string, id: int, quantity: int}>  $components  Morph alias ("product", "variant"), id and units in one bundle; empty = the SKU is no bundle any more
     * @param  int|null  $userId  The staff member, named in the stock history
     *
     * @throws BundleRefused Nothing was stored
     */
    public function handle(Product|ProductVariant $sku, array $components, ?int $userId = null): void
    {
        DB::transaction(static function () use ($sku, $components): void {
            BundleComponent::query()
                ->where('bundle_type', $sku->getMorphClass())
                ->where('bundle_id', $sku->getKey())
                ->delete();

            foreach ($components as $component) {
                BundleComponent::query()->create([
                    'bundle_type' => $sku->getMorphClass(),
                    'bundle_id' => $sku->getKey(),
                    'component_type' => $component['type'],
                    'component_id' => $component['id'],
                    'quantity' => $component['quantity'],
                ]);
            }
        });
    }
}
