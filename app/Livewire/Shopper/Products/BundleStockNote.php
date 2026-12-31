<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\Products;

use App\Livewire\Shopper\Bundles\BundleList;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Stock\BundleItem;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;
use Shopper\Core\Models\Contracts\Product as ProductContract;
use Shopper\Core\Models\Contracts\ProductVariant as VariantContract;

/**
 * The note the stock forms of a bundle SKU show in place of a stock change:
 * its stock follows its contents, changed on the Bundle page.
 */
final class BundleStockNote
{
    /** @param list<BundleItem> $items */
    public static function render(Product|ProductVariant|ProductContract|VariantContract $sku, array $items): Htmlable
    {
        return new HtmlString(view('livewire.shopper.products.bundle-stock-note', [
            'contents' => BundleList::contents($items),
            'sku' => $sku->sku,
        ])->render());
    }
}
