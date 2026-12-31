<?php

declare(strict_types=1);

namespace App\Models;

use App\Concerns\InteractsWithStorefrontMedia;
use App\Stock\HasBundleStock;
use App\Traits\HasProductPricing;
use Shopper\Models\ProductVariant as Model;

final class ProductVariant extends Model
{
    use HasBundleStock;
    use HasProductPricing;
    use InteractsWithStorefrontMedia;
}
