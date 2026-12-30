<?php

declare(strict_types=1);

namespace App\Support;

use App\Stock\BundleItem;

/**
 * How staff read what goes into a bundle on the pick list, the packing slip
 * and the order page: "2 × Case Clear (SET-19)", the component's units in
 * one bundle times the bundles sold.
 */
final class BundleContentsText
{
    public static function item(BundleItem $item, int $units = 1): string
    {
        $sku = filled($item->sku) ? ' ('.$item->sku.')' : '';

        return ($item->quantity * $units).' × '.$item->name.$sku;
    }

    /**
     * One line per component: real names run to 70 characters, and joined
     * by commas they read as one paragraph.
     *
     * @param  list<BundleItem>  $items
     * @return list<string>
     */
    public static function lines(array $items, int $units): array
    {
        return array_map(static fn (BundleItem $item): string => self::item($item, $units), $items);
    }
}
