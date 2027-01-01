<?php

declare(strict_types=1);

namespace App\Support;

use App\Stock\BundleItem;

/**
 * How staff read what goes into a bundle on the pick list, the packing slip
 * and the order page: what ONE bundle holds, and when more than one is
 * packed the total beside it, "2 × Case Clear (SET-19), total 4". Every
 * paper prints the same line for the same bundles under a heading that says
 * "per paket": the slip used to print the total where the pick list printed
 * one bundle's share, and a packer could pack twice what was sold.
 */
final class BundleContentsText
{
    public static function item(BundleItem $item, int $bundles = 1): string
    {
        $sku = filled($item->sku) ? ' ('.$item->sku.')' : '';
        $total = $bundles > 1 ? ', total '.($item->quantity * $bundles) : '';

        return $item->quantity.' × '.$item->name.$sku.$total;
    }

    /**
     * One line per component: real names run to 70 characters, and joined
     * by commas they read as one paragraph.
     *
     * @param  list<BundleItem>  $items
     * @return list<string>
     */
    public static function lines(array $items, int $bundles): array
    {
        return array_map(static fn (BundleItem $item): string => self::item($item, $bundles), $items);
    }
}
