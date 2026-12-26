import type {
  Cart,
  CheckoutAllocationItem,
  CheckoutPayload,
  OrderSummary,
  PaymentMethodOption,
  ShippingRate,
} from '@/lib/api';
import { formatMoney, parseApiDate } from '@/lib/format';

export const PIN_POINT_REGEX = /^\s*-?\d{1,2}(\.\d+)?\s*,\s*-?\d{1,3}(\.\d+)?\s*$/;

/** One message for what the server changed in the cart on this read, or null. */
export function cartNotice(cart: Cart | null | undefined): string | null {
  const notices = cart?.notices ?? [];
  return notices.length > 0 ? notices.join(' ') : null;
}

/** Why a cart line cannot be ordered as it stands, or null when the stock covers it. */
export function lineShortage(line: Pick<Cart['lines'][number], 'stock_left'>): string | null {
  if (typeof line.stock_left !== 'number') {
    return null;
  }
  return line.stock_left > 0 ? `Stok tinggal ${line.stock_left}` : 'Stok habis';
}

export function destinationResultScrollTarget(y: number, topOffset = 64): number {
  return Math.max(0, y - topOffset);
}

export function etaLabel(value?: string | number | null): string | null {
  if (value === null || value === undefined || value === '') {
    return 'Estimasi belum tersedia';
  }
  const text = String(value);
  return /hari|day|jam/i.test(text) ? `Estimasi ${text}` : `Estimasi ${text} hari`;
}

/**
 * Returns whether a shipping rate supports Cash on Delivery:
 * - `false` if any known COD flag (`is_cod`, `kiriminaja_cod`, `available_for_cash_on_delivery`) is explicitly false
 * - `true` if any known COD flag is explicitly true
 * - `null` when the rate does not carry COD capability metadata
 */
export function rateCodStatus(
  rate:
    | Pick<ShippingRate, 'is_cod' | 'kiriminaja_cod' | 'available_for_cash_on_delivery'>
    | null
    | undefined
): boolean | null {
  if (!rate) {
    return null;
  }
  const flags = [rate.is_cod, rate.kiriminaja_cod, rate.available_for_cash_on_delivery];
  if (flags.some((flag) => flag === false)) {
    return false;
  }
  if (flags.some((flag) => flag === true)) {
    return true;
  }
  return null;
}

/**
 * The COD badge of a courier row: what the courier can collect (`rateCodStatus`), and nothing
 * while the store sells no COD payment method. Without one the badge promised a choice the
 * payment list never offered.
 */
export function rateCodBadge(
  rate: Parameters<typeof rateCodStatus>[0],
  methods: readonly Pick<PaymentMethodOption, 'slug' | 'payment_type'>[] | null | undefined
): boolean | null {
  return (methods ?? []).some(isCodPaymentMethod) ? rateCodStatus(rate) : null;
}

export function rateSupportsCod(
  rate:
    | Pick<ShippingRate, 'is_cod' | 'kiriminaja_cod' | 'available_for_cash_on_delivery'>
    | null
    | undefined
): boolean {
  return rateCodStatus(rate) !== false;
}

export function allSelectedRatesSupportCod({
  isSplitShipment,
  allocation,
  shippingRates,
  selectedRate,
  shippingRatesByShipment,
  selectedRatesByShipment,
}: {
  isSplitShipment: boolean;
  allocation: Pick<CheckoutAllocationItem, 'inventory_id'>[];
  shippingRates: ShippingRate[];
  selectedRate: string | null;
  shippingRatesByShipment?: Record<string, ShippingRate[]>;
  selectedRatesByShipment: Record<string, string>;
}): boolean {
  if (!isSplitShipment) {
    if (!selectedRate) {
      return true;
    }
    const rate = shippingRates.find((row) => String(row.service_code) === selectedRate);
    return rateSupportsCod(rate);
  }

  for (const shipment of allocation) {
    const invKey = String(shipment.inventory_id);
    const pickedCode = selectedRatesByShipment[invKey];
    if (!pickedCode) {
      continue;
    }
    const pkgRates = shippingRatesByShipment?.[invKey] ?? [];
    const rate = pkgRates.find((row) => String(row.service_code) === pickedCode);
    if (!rateSupportsCod(rate)) {
      return false;
    }
  }

  return true;
}

export function isCodPaymentMethod(
  method: Pick<PaymentMethodOption, 'slug' | 'payment_type'> | null | undefined
): boolean {
  if (!method) {
    return false;
  }
  const slug = (method.slug ?? '').trim().toLowerCase();
  const type = (method.payment_type ?? '').trim().toLowerCase();
  return slug === 'cod' || type === 'cod';
}

export function paymentLimitNote(
  method: Pick<PaymentMethodOption, 'min_amount' | 'max_amount'>,
  amount: number,
  currency = 'IDR',
  formatMoneyFn: (amount: number | null | undefined, currency?: string) => string = formatMoney
): string | null {
  if (method.min_amount && amount < method.min_amount) {
    return `Minimal ${formatMoneyFn(method.min_amount, currency)} untuk metode ini.`;
  }
  if (method.max_amount && amount > method.max_amount) {
    return `Maksimal ${formatMoneyFn(method.max_amount, currency)} untuk metode ini.`;
  }
  return null;
}

export function paymentDisabledReason(
  method: Pick<PaymentMethodOption, 'slug' | 'payment_type' | 'min_amount' | 'max_amount'>,
  {
    amount,
    currency = 'IDR',
    ratesSupportCod,
  }: {
    amount: number;
    currency?: string;
    ratesSupportCod: boolean;
  },
  formatMoneyFn: (amount: number | null | undefined, currency?: string) => string = formatMoney
): string | null {
  const limit = paymentLimitNote(method, amount, currency, formatMoneyFn);
  if (limit !== null) {
    return limit;
  }
  if (isCodPaymentMethod(method) && !ratesSupportCod) {
    return 'Kurir yang dipilih tidak mendukung Cash on Delivery (COD).';
  }
  return null;
}

/**
 * What place order sends: the method, the total the screen shows, and the checkout it shows
 * (`checkout_revision`), so the server refuses an order for a checkout the website or another
 * device changed since. An API that predates the revision sends none, and none is sent back.
 */
export function placeOrderBody(
  paymentMethodId: number,
  expectedTotal: number,
  checkoutRevision: string | null | undefined
): { payment_method_id: number; expected_total: number; checkout_revision?: string } {
  return {
    payment_method_id: paymentMethodId,
    expected_total: expectedTotal,
    ...(checkoutRevision ? { checkout_revision: checkoutRevision } : {}),
  };
}

/**
 * A cart-wide write (empty the cart, apply or remove a coupon, buy now, save or pick the shipping
 * address) names the cart the screen shows as `cart_id`: once the website or another device
 * ordered or replaced that cart, the server refuses the write (409) instead of applying it to the
 * next one. A screen that shows no cart, or has not read one yet (after an order the app forgets
 * its cart until the next read), sends `cart_id: null`: the server then never acts on a cart with
 * lines the screen never showed. Leaving `cart_id` out is only for builds released before it.
 */
export function withShownCart<T extends object>(
  body: T,
  cart: Pick<Cart, 'id'> | null | undefined
): T & { cart_id: number | null } {
  return { ...body, cart_id: cart?.id ?? null };
}

/**
 * "Beli sekarang" (POST /cart/buy-now): the server replaces the cart the screen shows with this
 * product in one locked step, or changes nothing (a refused stock or price check keeps the cart).
 * Besides the cart, it names what the screen showed the cart holding (`cart_revision`): lines the
 * website or another device added since, also to a cart shown empty, are refused (409) instead of
 * replaced, and the screen reloads the cart. An API that predates the revision sends none.
 */
export function buyNowBody(
  item: { productId: number; variantId?: number | null; quantity: number },
  cart: Pick<Cart, 'id' | 'revision'> | null | undefined
): {
  product_id: number;
  variant_id?: number;
  quantity: number;
  cart_id: number | null;
  cart_revision?: string;
} {
  return {
    ...withShownCart(
      {
        product_id: item.productId,
        ...(item.variantId ? { variant_id: item.variantId } : {}),
        quantity: item.quantity,
      },
      cart
    ),
    ...(cart?.id != null && cart.revision ? { cart_revision: cart.revision } : {}),
  };
}

/**
 * The cart read after a refused "Beli sekarang": the cart buy now acts on, as stored. Unlike a
 * plain GET /cart it neither merges the device's guest cart into the account's nor creates a cart
 * (nor cleans a line, price or promo), so the refusal still changed nothing after it. An API that
 * predates `read_only` answers the plain read.
 */
export const SHOWN_CART_READ = '/cart?read_only=1';

/**
 * Whether a refused "Beli sekarang" reloads the cart (SHOWN_CART_READ): only when the cart changed
 * since the screen showed it (409), so a retry names the cart it holds now. A stock or price
 * refusal (422) changed nothing, and any other failure says nothing about the cart: the screen
 * keeps the cart it shows.
 */
export function buyNowRefusalReloadsCart(error: unknown): boolean {
  return (error as { status?: unknown } | null)?.status === 409;
}

/**
 * The courier the screen shows as picked: what the checkout answer stored, never the option the
 * tap asked for. A pick from the website or another device can land between this pick and its
 * answer; the radio then shows that courier, the one the answer's revision orders.
 */
export function courierSelection(
  data: Pick<CheckoutPayload, 'shipping_option'> &
    Partial<Pick<CheckoutPayload, 'shipping_options_by_shipment'>>
): { rate: string | null; byShipment: Record<string, string> } {
  const byShipment: Record<string, string> = {};
  for (const [inventoryId, code] of Object.entries(data.shipping_options_by_shipment ?? {})) {
    if (code != null && code !== '') {
      byShipment[inventoryId] = String(code);
    }
  }
  const code = data.shipping_option?.service_code;

  return { rate: code != null ? String(code) : null, byShipment };
}

/**
 * What a courier pick sends: the pick and the checkout the screen offered it on
 * (`checkout_revision`), so the server refuses a pick for an address the website or another device
 * saved meanwhile. An API that predates the revision sends none, and none is sent back.
 */
export function shippingOptionBody<
  Selection extends { service_code: string | number } | { rates: Record<string, string> },
>(
  pick: Selection,
  checkoutRevision: string | null | undefined
): Selection & { checkout_revision?: string } {
  return { ...pick, ...(checkoutRevision ? { checkout_revision: checkoutRevision } : {}) };
}

/**
 * The payment method the screen shows after a checkout answer. A method is picked for one
 * checkout version: once the revision moves on (another courier, address or coupon here, on the
 * website or on another device) the screen shows only what the server holds for the new version,
 * usually nothing, so a method picked for the previous delivery is never submitted for the new
 * one. Within one version the screen also follows a method the server changed (servers before
 * 2026-12 remembered the method of a refused order), and keeps the buyer's own tap while the
 * server answers the same method (`serverMethodId`: what the previous answer held, now always
 * none) as before.
 */
export function paymentSelectionAfter(
  current: {
    methodId: number | null;
    revision: string | null | undefined;
    serverMethodId: number | null | undefined;
  },
  next: Partial<Pick<CheckoutPayload, 'checkout_revision' | 'payment'>> &
    Pick<CheckoutPayload, 'payment_methods'>
): number | null {
  const kept = next.payment?.id ?? null;
  if (
    (next.checkout_revision ?? null) === (current.revision ?? null) &&
    kept === (current.serverMethodId ?? null)
  ) {
    return current.methodId;
  }

  return kept != null && next.payment_methods.some((method) => method.id === kept) ? kept : null;
}

const words = (text: string): string =>
  ` ${text
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, ' ')
    .trim()} `;

/** "J&T Express - EZ", as `courierTitle()` in resources/js/lib/courier.ts writes it on web. */
export function courierLabel(
  rate:
    | { carrier_name?: string | null; carrier_code?: string | null; service_name?: string | null }
    | null
    | undefined
): string | null {
  const carrier = rate?.carrier_name || rate?.carrier_code?.toUpperCase() || '';
  const service = rate?.service_name ?? '';
  if (!carrier || words(service).includes(words(carrier))) {
    return service || carrier || null;
  }

  return service ? `${carrier} - ${service}` : carrier;
}

/**
 * Who and where the order ships to and with which courier, as the checkout stores it: shown next
 * to "Buat pesanan" so the buyer confirms the delivery the order is placed for.
 */
export function deliveryReview(
  data: Pick<CheckoutPayload, 'shipping_address' | 'shipping_option'> &
    Partial<Pick<CheckoutPayload, 'shipping_options_by_shipment' | 'shipping_rates_by_shipment'>>
): {
  receiver: string;
  phone: string | null;
  street: string;
  region: string;
  courier: string | null;
} | null {
  const address = data.shipping_address;
  if (!address) {
    return null;
  }
  const packages = Object.entries(data.shipping_options_by_shipment ?? {}).filter(
    ([, code]) => code != null && code !== ''
  );
  const courier =
    packages.length > 1
      ? packages
          .map(([inventoryId, code]) =>
            courierLabel(
              (data.shipping_rates_by_shipment?.[inventoryId] ?? []).find(
                (rate) => String(rate.service_code) === String(code)
              )
            )
          )
          .filter((label): label is string => Boolean(label))
          .join(' + ') || null
      : courierLabel(data.shipping_option);

  return {
    receiver: [address.first_name, address.last_name].filter(Boolean).join(' '),
    phone: address.phone_number || null,
    street: streetLine(address),
    region: [address.city, [address.state, address.postal_code].filter(Boolean).join(' ')]
      .filter(Boolean)
      .join(', '),
    courier,
  };
}

/** The street with its detail (floor, block), as the courier gets it. */
export function streetLine(address: {
  street_address?: string | null;
  street_address_plus?: string | null;
}): string {
  return [address.street_address, address.street_address_plus].filter(Boolean).join(', ');
}

/**
 * Place order was refused (a price or promo changed, stock sold out meanwhile): the checkout is
 * loaded again, so the screen shows what an order would cost now next to the server's message.
 */
export function orderRefused(error: unknown): boolean {
  return (error as { status?: unknown } | null)?.status === 422;
}

export function resolveEmptyShippingHint({
  addressPresent,
  searchEnabled,
  shippingRatesHint,
}: {
  addressPresent: boolean;
  searchEnabled: boolean;
  shippingRatesHint?: string | null;
}): string {
  const hint = shippingRatesHint?.trim();
  if (hint) {
    return hint;
  }
  if (!addressPresent) {
    return 'Isi alamat dulu untuk melihat pilihan kurir dan ongkir.';
  }
  return searchEnabled
    ? 'Ongkir belum tersedia untuk alamat ini. Coba kecamatan lain.'
    : 'Ongkir belum tersedia untuk alamat ini. Periksa kembali alamat pengirimanmu.';
}

export function resolveDestinationSearchError(
  error: unknown,
  errorMessageFn: (error: unknown, fallback?: string) => string
): string {
  return errorMessageFn(error, 'Pencarian kecamatan sedang gangguan. Coba lagi beberapa menit.');
}

export function matchPlacedOrder(
  orders: OrderSummary[],
  submittedAtMs: number,
  parseDateFn: (value?: string | null) => Date | null = parseApiDate
): string | null {
  const latest = orders.find((row) => {
    const status = (row.status ?? '').toLowerCase();
    if (status === 'cancelled' || status === 'canceled') {
      return false;
    }
    const ts = parseDateFn(row.created_at)?.getTime();
    return ts !== undefined && ts >= submittedAtMs - 60_000;
  });

  return latest ? latest.number : null;
}

export async function findPlacedOrderWith(
  fetcher: <T>(path: string) => Promise<T>,
  submittedAtMs: number,
  parseDateFn: (value?: string | null) => Date | null = parseApiDate
): Promise<{ state: 'placed'; number: string } | { state: 'none' } | { state: 'unknown' }> {
  try {
    const cart = await fetcher<{ data: Cart }>('/cart');
    if ((cart.data?.lines ?? []).length > 0) {
      return { state: 'none' };
    }
    // Query unfiltered /orders (not ?status=unpaid) so newly placed COD orders are also recovered.
    const orders = await fetcher<{ data: OrderSummary[] }>('/orders');
    const matched = matchPlacedOrder(orders.data ?? [], submittedAtMs, parseDateFn);

    return matched ? { state: 'placed', number: matched } : { state: 'unknown' };
  } catch {
    return { state: 'unknown' };
  }
}
