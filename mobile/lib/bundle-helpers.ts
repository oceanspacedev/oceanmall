/** One component of a bundle SKU, as the API sends it in `bundle_items`. */
export type BundleItem = { name: string; quantity: number };

/**
 * The server sends `bundle_items: null` for a SKU that is no bundle, or one whose only component
 * is the same item once. Servers released before bundles send no field at all.
 */
export type BundleItems = BundleItem[] | null;

/** The lines under "Isi paket", one per component: "1 × Case Clear". Empty = show nothing. */
export function bundleLines(items: readonly BundleItem[] | null | undefined): string[] {
  if (!Array.isArray(items)) {
    return [];
  }

  return items
    .filter(
      (item) =>
        typeof item?.name === 'string' &&
        item.name.trim() !== '' &&
        Number.isInteger(item.quantity) &&
        item.quantity >= 1
    )
    .map((item) => `${item.quantity} × ${item.name.trim()}`);
}

/**
 * The bundle contents of what the product screen would add to the cart now: the picked variant
 * of a product with variants (nothing while none is picked), else the product itself.
 */
export function pickedBundleLines(
  product: { bundle_items?: BundleItems; variants?: { id: number; bundle_items?: BundleItems }[] },
  variantId: number | null
): string[] {
  const variants = product.variants ?? [];

  if (variants.length === 0) {
    return bundleLines(product.bundle_items);
  }

  return bundleLines(variants.find((variant) => variant.id === variantId)?.bundle_items);
}

/** What a screen reader says for the contents: "isi per paket: 1 Case Clear, 2 Tempered Glass". */
export function bundleSpeech(lines: readonly string[]): string {
  return lines.length === 0 ? '' : `isi per paket: ${lines.join(', ').replaceAll(' × ', ' ')}`;
}
