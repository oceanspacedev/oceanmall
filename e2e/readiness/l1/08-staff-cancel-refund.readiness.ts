import { expect, test } from '@playwright/test';
import {
    loginCpanel,
    probe,
    readState,
    saveEvidence,
    screenshot,
    stock,
} from './helpers';

/**
 * L1-020: the customer paid, Komerce Delivery booked the parcel (AWB issued, not picked up),
 * then the store cancels: staff cancel in cpanel, the Delivery order is cancelled at Komerce,
 * and finance records the refund paid back by bank transfer.
 */
test('L1-020 staff cancel a paid, booked order and record the refund', async ({ page }) => {
    test.setTimeout(300_000);
    // ORD-20261211-000059 was used before the D-L1-006 fix; the rerun names another paid, booked order.
    const number = process.env.L1_ORDER ?? readState().retryOrder;
    const sku = 'ORAIMO-OCW-E5184';
    const before = probe(number);
    const stockBefore = stock(sku);
    expect(before.order.payment_status).toBe('paid');

    await loginCpanel(page);
    await page.goto(`/cpanel/orders/${before.order.id}/detail`);
    await page.waitForLoadState('networkidle');
    // Filament's modal wrapper has no height: wait for its fields instead.
    const reason = page.getByLabel('Alasan Pembatalan');
    await page.getByRole('button', { name: 'Tindakan lainnya' }).click();
    await page.getByRole('button', { name: 'Batalkan Pesanan' }).click();
    await expect(reason).toBeVisible();
    await reason.fill('Stok rusak saat dikemas, dana dikembalikan');
    await expect(page.getByLabel(/Buat tiket refund/)).toBeChecked();
    await screenshot(page, 'L1-020-cancel-confirm');
    await page.getByRole('button', { name: 'Konfirmasi' }).click();
    await expect(page.locator('main')).toContainText(/Dibatalkan/, { timeout: 30_000 });
    await screenshot(page, 'L1-020-cancelled');
    const cancelled = probe(number);
    const stockAfterCancel = stock(sku);

    // Refund ledger on the order page.
    await page.getByRole('spinbutton', { name: /Nominal Refund/ }).fill(String(before.order.price_amount));
    await page.getByPlaceholder('Ref transfer / gateway').fill('TRF-L1-020');
    await page.getByPlaceholder('Alasan wajib refund').fill('Pesanan dibatalkan toko setelah dibayar');
    await page.getByRole('button', { name: 'Catat Refund' }).click();
    await expect(page.locator('main')).toContainText(/TRF-L1-020|Total Refund: Rp\s?88\.900/, { timeout: 30_000 });
    await screenshot(page, 'L1-020-refund-recorded');
    const refunded = probe(number);
    const margin = await page.request.get('/cpanel/reports/finance/export?tab=margin&format=csv').then((r) => r.text());
    const marginRow = margin.split('\n').find((line) => line.includes(number)) ?? '(no margin row)';

    saveEvidence('L1-020-staff-cancel-refund.txt', [
        `stock ${sku}: before ${stockBefore.stock[sku]}, after the cancel ${stockAfterCancel.stock[sku]}`,
        `finance margin row: ${marginRow}`,
        JSON.stringify({ before: { order: before.order, shipments: before.shipments }, cancelled: { order: cancelled.order, shipments: cancelled.shipments, notifications: cancelled.customer_notifications, mail: cancelled.mail }, refunded: { order: refunded.order, refunds: refunded.refunds } }, null, 2),
    ].join('\n'));

    expect(cancelled.order.status).toBe('cancelled');
    expect(String((cancelled.shipments[0].metadata?.komerce as Record<string, unknown> | undefined)?.cancel_response ?? cancelled.shipments[0].status)).toMatch(/cancel/i);
    expect(refunded.refunds).toHaveLength(1);
    expect(Number(refunded.refunds[0].amount)).toBe(before.order.price_amount);
});
