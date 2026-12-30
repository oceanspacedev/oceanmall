<?php

declare(strict_types=1);

namespace App\Stock;

use App\Models\ProductVariant;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * A bundle's components changed while StockLock waited for its rows: the rows
 * it holds are not the ones the bundle takes now. Nothing was written; the
 * transaction is refused and the buyer looks at the cart again.
 */
final class BundleChanged extends RuntimeException
{
    public function __construct(public readonly Model $sku)
    {
        parent::__construct(sprintf('Isi paket %s baru saja diubah. Periksa lagi keranjangmu.', self::name($sku)));
    }

    /** The SKU as a buyer reads it: "Product / Variant", or the product's name. */
    public static function name(Model $sku): string
    {
        if ($sku instanceof ProductVariant) {
            $sku->loadMissing('product:id,name');

            return trim($sku->product?->name.' / '.$sku->name, ' /');
        }

        return (string) $sku->getAttribute('name');
    }
}
