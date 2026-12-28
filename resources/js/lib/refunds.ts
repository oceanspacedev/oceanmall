/** Payment statuses of an order whose own total was paid. */
const TOOK_PAYMENT = ['paid', 'partially_refunded', 'refunded'];

/**
 * What the buyer paid for the order once the money sent back is taken off, or null when the order's
 * total was never paid: a voided order's refund came out of a payment that landed after it was
 * cancelled, so the total less that refund is no payment of anyone's. The app's twin is
 * `paidAfterRefunds()` in mobile/lib/order-status.ts.
 */
export function paidAfterRefunds(
    paymentStatus: string,
    total: number,
    refunded: number,
): number | null {
    return TOOK_PAYMENT.includes(paymentStatus)
        ? Math.max(0, total - refunded)
        : null;
}
