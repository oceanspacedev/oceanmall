import type { PillTone } from '@/components/shop';
import type { OrderSummary } from '@/lib/api';

export type OrderTab = 'unpaid' | 'processing' | 'shipped' | 'completed' | 'cancelled';

/**
 * The one vocabulary for an order's stage. The tab strip on Pesanan, the pill on each order card
 * and the banner on the detail page all read these five labels (plus "Menunggu kurir" and "Tiba di
 * tujuan", the first and last state of "Dikirim", and "Dana dikembalikan" under "Dibatalkan"), so
 * the customer sees the same word everywhere. The web's order-status-badge.vue words them alike.
 */
export const ORDER_TABS: { key: OrderTab | 'all'; label: string }[] = [
  { key: 'all', label: 'Semua' },
  { key: 'unpaid', label: 'Belum bayar' },
  { key: 'processing', label: 'Diproses' },
  { key: 'shipped', label: 'Dikirim' },
  { key: 'completed', label: 'Selesai' },
  { key: 'cancelled', label: 'Dibatalkan' },
];

type StageInput = Pick<
  OrderSummary,
  | 'status'
  | 'payment_status'
  | 'shipping_status'
  | 'cancelled_at'
  | 'payment_driver'
  | 'awaiting_pickup'
  | 'is_cod'
> & {
  /** Present on the detail payload; the list payload has none. */
  shipments?: {
    status?: string | null;
    is_superseded?: boolean;
    awb?: string | null;
    tracking_number?: string | null;
  }[];
  payment_action?: { kind?: string | null } | null;
};

function isManualUnpaid(order: StageInput): boolean {
  return order.payment_driver === 'manual' || order.payment_action?.kind === 'none';
}

export type OrderStage = {
  key: OrderTab;
  label: string;
  tone: PillTone;
  hint: string;
};

const CANCELLED_STATUSES = ['cancelled', 'canceled'];
const CLOSED_PAYMENTS = ['voided', 'refunded'];
/** Shipment statuses (not the order's) from the courier registration onwards. */
const SHIPPED_SHIPMENT = /labeled|picked_up|shipped|in_transit|delivered/;
const MOVING_SHIPMENT = /picked_up|shipped|in_transit|delivered/;

export function isCancelled(
  order: Pick<OrderSummary, 'status' | 'payment_status' | 'cancelled_at'>
): boolean {
  return wasCancelled(order) || CLOSED_PAYMENTS.includes(order.payment_status);
}

/** Cancelled, archived by staff since or not. */
function wasCancelled(order: Pick<OrderSummary, 'status' | 'cancelled_at'>): boolean {
  return (
    CANCELLED_STATUSES.includes(order.status) ||
    (order.status === 'archived' && Boolean(order.cancelled_at))
  );
}

/**
 * The store holds the order's money. A partly refunded order was paid: it is not payable again,
 * and what is left of it still ships.
 */
export function isPaid(order: Pick<OrderSummary, 'payment_status'>): boolean {
  return order.payment_status === 'paid' || order.payment_status === 'partially_refunded';
}

/**
 * What the buyer paid for the order once the money sent back is taken off, or null when the
 * order's total was never paid: a voided order's refund came out of a payment that landed after it
 * was cancelled, so the total less that refund is no payment of anyone's. The web's twin is
 * `paidAfterRefunds()` in resources/js/lib/refunds.ts.
 */
export function paidAfterRefunds(
  order: Pick<OrderSummary, 'payment_status'>,
  total: number,
  refunded: number
): number | null {
  return isPaid(order) || order.payment_status === 'refunded'
    ? Math.max(0, total - refunded)
    : null;
}

/**
 * Whether the customer may review the items: the backend accepts a review once the order is
 * completed or delivered (its purchaser check), so the button is offered under the same rule.
 */
export function canReviewOrder(order: Pick<OrderSummary, 'status' | 'shipping_status'>): boolean {
  return order.status === 'completed' || order.shipping_status === 'delivered';
}

/** The parcels still in the order: not cancelled, not replaced by a reship. */
function liveShipments(order: StageInput) {
  return (order.shipments ?? []).filter(
    (shipment) => (shipment.status ?? '').toLowerCase() !== 'cancelled' && !shipment.is_superseded
  );
}

/** Booked with the courier, not collected yet: the server says so, older ones only by status. */
function waitsForPickup(order: StageInput): boolean {
  if (order.awaiting_pickup !== undefined) {
    return order.awaiting_pickup;
  }
  const statuses = liveShipments(order).map((shipment) => (shipment.status ?? '').toLowerCase());

  return (
    statuses.some((status) => status === 'labeled') &&
    !statuses.some((status) => MOVING_SHIPMENT.test(status))
  );
}

/** One customer-facing stage per order, mirroring the API's order tabs. */
export function orderStage(order: StageInput): OrderStage {
  // Money back without a cancellation, as after a return: it was not cancelled, but its tab is.
  if (order.payment_status === 'refunded' && !wasCancelled(order)) {
    return {
      key: 'cancelled',
      label: 'Dana dikembalikan',
      tone: 'muted',
      hint: 'Dana pesanan ini sudah dikembalikan.',
    };
  }
  if (isCancelled(order)) {
    return { key: 'cancelled', label: 'Dibatalkan', tone: 'muted', hint: 'Pesanan dibatalkan.' };
  }
  if (order.status === 'completed') {
    return {
      key: 'completed',
      label: 'Selesai',
      tone: 'success',
      hint: 'Pesanan sudah diterima.',
    };
  }
  if (order.shipping_status && order.shipping_status !== 'unfulfilled') {
    if (order.shipping_status === 'delivered') {
      return {
        key: 'shipped',
        label: 'Tiba di tujuan',
        tone: 'navy',
        // A paid order completes by itself; cash on delivery waits for the store.
        hint: isPaid(order)
          ? 'Paket sudah sampai.'
          : 'Paket sudah sampai. Menunggu konfirmasi pembayaran dari toko.',
      };
    }

    return waitsForPickup(order)
      ? {
          key: 'shipped',
          label: 'Menunggu kurir',
          tone: 'navy',
          hint: 'Pesanan sudah terdaftar di kurir, menunggu penjemputan.',
        }
      : {
          key: 'shipped',
          label: 'Dikirim',
          tone: 'navy',
          hint: 'Paket sedang dalam perjalanan.',
        };
  }
  // Cash on delivery is paid at the door: until then the store prepares it, as its tab says.
  if (!isPaid(order) && !order.is_cod) {
    return {
      key: 'unpaid',
      label: 'Belum bayar',
      tone: 'warning',
      hint: isManualUnpaid(order)
        ? 'Pesananmu dicatat. Pembayaran dikonfirmasi oleh toko.'
        : 'Selesaikan pembayaran sebelum batas waktu.',
    };
  }

  return {
    key: 'processing',
    label: 'Diproses',
    tone: 'navy',
    hint: 'Pesananmu sedang disiapkan.',
  };
}

export type OrderStepKey = 'ordered' | 'paid' | 'packed' | 'shipped' | 'delivered' | 'done';

export type OrderStep = {
  key: OrderStepKey | 'cancelled';
  label: string;
  done: boolean;
};

/**
 * The progress strip on the detail page: Dipesan, Dibayar, Dikemas, Dikirim, Tiba, Selesai.
 * A later step being done implies the earlier ones are (an order can be completed without a
 * shipment row, for example), so the strip never shows a gap. A cancelled order is a single
 * "Dibatalkan" step instead.
 */
export function orderSteps(order: StageInput): OrderStep[] {
  if (isCancelled(order)) {
    return [{ key: 'cancelled', label: 'Dibatalkan', done: true }];
  }

  const shipments = liveShipments(order);
  const completed = order.status === 'completed';
  const shippingStatus = order.shipping_status ?? 'unfulfilled';
  const hasAwb = shipments.some((shipment) => Boolean(shipment.awb || shipment.tracking_number));

  const flags: boolean[] = [
    true,
    isPaid(order) || completed,
    shippingStatus !== 'unfulfilled' || hasAwb,
    !waitsForPickup(order) &&
      (shipments.some((shipment) => SHIPPED_SHIPMENT.test((shipment.status ?? '').toLowerCase())) ||
        ['shipped', 'partially_shipped', 'partially_delivered', 'delivered'].includes(
          shippingStatus
        )),
    shippingStatus === 'delivered' || completed,
    completed,
  ];
  for (let index = flags.length - 2; index >= 0; index -= 1) {
    flags[index] = flags[index] || flags[index + 1];
  }
  // Shipping never implies payment: a COD order ships before it is paid.
  flags[1] = isPaid(order) || completed;

  const labels: [OrderStepKey, string][] = [
    ['ordered', 'Dipesan'],
    ['paid', 'Dibayar'],
    ['packed', 'Dikemas'],
    ['shipped', 'Dikirim'],
    ['delivered', 'Tiba'],
    ['done', 'Selesai'],
  ];

  return labels.map(([key, label], index) => ({ key, label, done: flags[index] }));
}
