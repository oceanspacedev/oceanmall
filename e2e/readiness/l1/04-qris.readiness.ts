import { expect, test } from '@playwright/test';
import {
    artisan,
    placeOrder,
    probe,
    registerCustomer,
    saveEvidence,
    screenshot,
    stock,
    writeState,
} from './helpers';

/**
 * L1-015: a new customer pays by QRIS (Komerce Payment API, QRISLY has no QRIS id),
 * the payment is received (simulate-payment: the real paid path with the provider's
 * status answer stubbed), Komerce Delivery books the parcel, and the customer
 * confirms receipt while it is on its way (L1-012, customer path).
 */
test('L1-015 QRIS order is paid, booked, and confirmed received by the customer', async ({ page }) => {
    test.setTimeout(300_000);
    const sku = 'ORAIMO-OCW-E5184';
    const before = stock(sku);
    const customer = await registerCustomer(page, 'qris');

    const number = await placeOrder(page, {
        items: [{ slug: 'oraimo-cannon-charger-18w-pd-2-0-ocw-e5184', quantity: 1 }],
        method: 'QRIS',
    });
    writeState({ qrisOrder: number, qrisCustomer: customer.email });
    await expect(page.getByRole('img', { name: 'Kode QRIS' })).toBeVisible();
    await expect(page.getByRole('button', { name: /salin kode qris/i })).toBeVisible();
    await screenshot(page, 'L1-015-qris-instructions');
    const instructions = await page.locator('main').innerText();
    const placed = probe(number);
    const reserved = stock(sku);

    const paid = artisan('komerce:simulate-payment', number);
    await expect.poll(() => probe(number).shipments[0]?.awb ?? null, { timeout: 90_000, intervals: [3_000] }).toBeTruthy();
    const booked = probe(number);

    await page.goto(`/account/orders/${placed.order.id}`);
    await expect(page.locator('main')).toContainText(/Dikirim/);
    await page.getByRole('button', { name: 'Tandai sudah diterima' }).click();
    await expect(page.locator('main')).toContainText(/pesanan selesai/i);
    await screenshot(page, 'L1-015-confirmed-by-customer');
    const done = probe(number);

    saveEvidence('L1-015-qris.txt', [
        `customer: ${customer.email}`,
        '--- success page ---',
        instructions,
        `stock ${sku}: before ${before.stock[sku]}, after order ${reserved.stock[sku]}, after completion ${stock(sku).stock[sku]}`,
        `--- komerce:simulate-payment ${number} ---`,
        paid,
        '--- placed ---',
        JSON.stringify({ order: placed.order, payment_transactions: placed.payment_transactions, money_check: placed.money_check }, null, 2),
        '--- booked ---',
        JSON.stringify({ order: booked.order, shipments: booked.shipments }, null, 2),
        '--- confirmed by the customer ---',
        JSON.stringify({ order: done.order, shopper_order_shipping: done.shopper_order_shipping, notifications: done.customer_notifications, mail: done.mail }, null, 2),
    ].join('\n'));

    const qris = placed.payment_transactions[0].data as Record<string, unknown>;
    expect(qris.payment_type).toBe('qris');
    expect(String(qris.qris_string ?? '')).not.toBe('');
    expect(placed.money_check.matches).toBe(true);
    expect(reserved.stock[sku]).toBe(before.stock[sku] - 1);
    expect(paid).toContain('payment=paid');
    expect(done.order.status).toBe('completed');
    expect(done.customer_notifications.map((n) => n.kind)).toEqual(expect.arrayContaining(['awaiting_payment', 'paid', 'shipped']));
});
