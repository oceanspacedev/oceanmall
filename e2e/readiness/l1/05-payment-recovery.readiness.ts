import { readFileSync, writeFileSync } from 'node:fs';
import path from 'node:path';
import { expect, test } from '@playwright/test';
import {
    artisan,
    artisanResult,
    customerPassword,
    loginCpanel,
    loginCustomer,
    paymentWebhook,
    php,
    placeOrder,
    probe,
    readState,
    root,
    registerCustomer,
    saveEvidence,
    screenshot,
    stock,
    writeState,
} from './helpers';

/**
 * Unpaid-order recovery on the real Komerce Payment sandbox: expiry (L1-018), the customer
 * cancelling (L1-019), status sync and pay-again (L1-021/022), and the payment callback
 * edge cases (L1-023 to L1-026). One customer with a saved Jakarta address.
 */
test.describe.configure({ mode: 'serial' });

const CHARGER = { slug: 'oraimo-cannon-charger-18w-pd-2-0-ocw-e5184', sku: 'ORAIMO-OCW-E5184' };
const TRIMMER = { slug: 'oraimo-smart-trimmer-5w-opc-cl30', sku: 'ORAIMO-OPC-CL30' };

test('L1-018 an unpaid BRI VA order expires: stock and coupon come back', async ({ page }) => {
    test.setTimeout(300_000);
    const customer = await registerCustomer(page, 'recovery');
    writeState({ recoveryCustomer: customer.email });
    const before = stock(CHARGER.sku, TRIMMER.sku, '--coupon=OCEAN10');

    const number = await placeOrder(page, {
        items: [{ slug: CHARGER.slug, quantity: 2 }, { slug: TRIMMER.slug }],
        coupon: 'OCEAN10',
        method: 'BRI Virtual Account',
    });
    writeState({ expiryOrder: number });
    await screenshot(page, 'L1-018-bri-instructions');
    const placed = probe(number);
    const held = stock(CHARGER.sku, TRIMMER.sku, '--coupon=OCEAN10');

    // Simulated time: the stored expiry moves 5 minutes into the past.
    const shifted = php('shift-expiry.php', number);
    const run = artisan('orders:expire-unpaid');
    const expired = probe(number);
    const after = stock(CHARGER.sku, TRIMMER.sku, '--coupon=OCEAN10');

    await page.goto(`/account/orders/${placed.order.id}`);
    await expect(page.locator('main')).toContainText(/Dibatalkan/);
    await screenshot(page, 'L1-018-customer-sees-cancelled');

    saveEvidence('L1-018-expiry.txt', [
        `stock and coupon before: ${JSON.stringify(before)}`,
        `while unpaid:            ${JSON.stringify(held)}`,
        `after expiry:            ${JSON.stringify(after)}`,
        shifted,
        '$ php artisan orders:expire-unpaid',
        run,
        JSON.stringify({ placed: placed.order, money: placed.money_check, expired: expired.order, payment_transactions: expired.payment_transactions, redemptions: expired.discount_redemptions, released: expired.order.metadata, notifications: expired.customer_notifications, mail: expired.mail }, null, 2),
    ].join('\n'));

    expect(placed.money_check.matches).toBe(true);
    expect(held.stock[CHARGER.sku]).toBe(before.stock[CHARGER.sku] - 2);
    expect(held.coupon?.total_use).toBe((before.coupon?.total_use ?? 0) + 1);
    expect(expired.order.status).toBe('cancelled');
    expect(after.stock[CHARGER.sku]).toBe(before.stock[CHARGER.sku]);
    expect(after.stock[TRIMMER.sku]).toBe(before.stock[TRIMMER.sku]);
    expect(after.coupon?.total_use).toBe(before.coupon?.total_use);
    expect(expired.discount_redemptions[0]?.released_at).toBeTruthy();
});

test('L1-019 the customer cancels an unpaid Mandiri VA order', async ({ page }) => {
    test.setTimeout(300_000);
    const state = readState();
    await loginCustomer(page, state.recoveryCustomer, customerPassword);
    const before = stock(TRIMMER.sku, '--coupon=OCEAN10');
    const number = await placeOrder(page, { items: [{ slug: TRIMMER.slug }], coupon: 'OCEAN10', method: 'Mandiri Virtual Account' });
    writeState({ cancelOrder: number });
    const placed = probe(number);

    await page.goto(`/account/orders/${placed.order.id}`);
    await page.getByRole('button', { name: 'Batalkan pesanan' }).click();
    await page.getByPlaceholder('Alasan pembatalan (opsional)').fill('Salah pilih bank');
    await page.getByRole('button', { name: 'Ya, batalkan pesanan' }).click();
    await expect(page.locator('main')).toContainText(/Dibatalkan/);
    await screenshot(page, 'L1-019-cancelled-by-customer');
    const cancelled = probe(number);
    const after = stock(TRIMMER.sku, '--coupon=OCEAN10');

    saveEvidence('L1-019-customer-cancel.txt', JSON.stringify({ before, after, order: cancelled.order, payment_transactions: cancelled.payment_transactions, redemptions: cancelled.discount_redemptions, notifications: cancelled.customer_notifications, mail: cancelled.mail }, null, 2));
    expect(cancelled.order.status).toBe('cancelled');
    expect(after.stock[TRIMMER.sku]).toBe(before.stock[TRIMMER.sku]);
    expect(after.coupon?.total_use).toBe(before.coupon?.total_use);
});

test('L1-021/022 status sync stays pending; after the QRIS expires at Komerce the customer pays again', async ({ page }) => {
    // Real time: the sandbox QRIS expires 5 minutes after it is made. Run with the
    // scheduler paused, or the expiry sweep may cancel the order first.
    test.setTimeout(720_000);
    const state = readState();
    await loginCustomer(page, state.recoveryCustomer, customerPassword);
    const number = await placeOrder(page, { items: [{ slug: CHARGER.slug }], method: 'QRIS' });
    writeState({ retryOrder: number });
    const first = probe(number);

    await page.goto(`/account/orders/${first.order.id}`);
    const sync = page.waitForResponse((r) => r.url().includes('/sync-payment'));
    await page.getByRole('button', { name: /cek status/i }).first().click();
    const syncStatus = (await sync).status();
    await expect(page.locator('main')).toContainText(/Menunggu pembayaran|Belum dibayar/);
    await screenshot(page, 'L1-022-sync-still-pending');

    const renew = page.getByRole('button', { name: 'Buat ulang pembayaran' });
    await expect.poll(async () => {
        await page.reload();

        return renew.isVisible();
    }, { timeout: 600_000, intervals: [30_000] }).toBe(true);
    await screenshot(page, 'L1-021-qris-expired');
    await renew.click();
    await expect(page.locator('main')).toContainText('Instruksi pembayaran baru sudah siap');
    await screenshot(page, 'L1-021-new-qris');
    const second = probe(number);
    const paid = artisan('komerce:simulate-payment', number);
    const settled = probe(number);

    saveEvidence('L1-021-retry.txt', [
        `sync-payment: HTTP ${syncStatus}`,
        `first payment:  ${JSON.stringify(first.order.metadata)}`,
        `second payment: ${JSON.stringify(second.order.metadata)}`,
        `transactions:   ${JSON.stringify(second.payment_transactions, null, 2)}`,
        paid,
        JSON.stringify({ order: settled.order, payment_transactions: settled.payment_transactions }, null, 2),
    ].join('\n'));

    const ref = (o: typeof first) => String((o.order.metadata as { komerce?: { payment_ref?: string } }).komerce?.payment_ref);
    expect(syncStatus).toBeLessThan(400);
    expect(ref(second)).not.toBe(ref(first));
    expect(settled.order.payment_status).toBe('paid');
    expect(settled.payment_transactions.some((t) => t.type === 'capture' && t.reference === ref(second))).toBe(true);
});

test('L1-027 the payment provider fails while the order is placed; the customer pays from the order page', async ({ page }) => {
    test.setTimeout(300_000);
    const state = readState();
    await loginCustomer(page, state.recoveryCustomer, customerPassword);
    const env = path.join(root, '.env');
    const original = readFileSync(env, 'utf8');
    let number = '';

    // The Payment API is unreachable while the order is placed (reserved .invalid host).
    writeFileSync(env, `${original.trimEnd()}\nKOMERCE_PAYMENT_BASE_URL=https://api-sandbox.collaborator.komerce.invalid/user\n`);

    try {
        number = await placeOrder(page, { items: [{ slug: TRIMMER.slug }], method: 'BCA Virtual Account' });
    } finally {
        writeFileSync(env, original);
    }

    writeState({ providerDownOrder: number });
    const failed = probe(number);
    await screenshot(page, 'L1-027-payment-setup-failed');
    const landing = await page.locator('main').innerText();

    await page.goto(`/account/orders/${failed.order.id}`);
    await page.getByRole('button', { name: /bayar sekarang|buat ulang pembayaran/i }).click();
    await expect(page.locator('main')).toContainText(/Nomor Virtual Account|Instruksi pembayaran baru sudah siap/);
    await screenshot(page, 'L1-027-paid-from-order-page');
    const recovered = probe(number);

    saveEvidence('L1-027-payment-provider-down.txt', [
        '--- page after placing the order while the Payment API was unreachable ---',
        landing,
        JSON.stringify({ failed: { order: failed.order, payment_transactions: failed.payment_transactions, stock: failed.items.map((i) => [i.sku, i.stock_now]) }, recovered: { order: recovered.order, payment_transactions: recovered.payment_transactions } }, null, 2),
    ].join('\n'));

    expect(failed.order.status).toBe('new');
    expect(failed.order.payment_status).toBe('pending');
    expect(failed.payment_transactions.filter((t) => t.status === 'pending')).toHaveLength(0);
    expect(recovered.payment_transactions.some((t) => t.type === 'initiate' && t.status === 'pending')).toBe(true);
});

test('L1-023..026 payment callbacks: bad signature, unverified PAID, duplicate, stale, paid after cancel', async ({ page }) => {
    test.setTimeout(300_000);
    const state = readState();
    const paidOrder = probe(state.retryOrder);
    const paidRef = String((paidOrder.order.metadata as { komerce?: { payment_ref?: string } }).komerce?.payment_ref);
    const cancelled = probe(state.cancelOrder);
    const cancelledRef = String((cancelled.order.metadata as { komerce?: { payment_ref?: string } }).komerce?.payment_ref);

    await loginCustomer(page, state.recoveryCustomer, customerPassword);
    const pendingNumber = await placeOrder(page, { items: [{ slug: TRIMMER.slug }], method: 'Permata Virtual Account' });
    const pending = probe(pendingNumber);
    const pendingRef = String((pending.order.metadata as { komerce?: { payment_ref?: string } }).komerce?.payment_ref);

    const badSignature = await paymentWebhook(page, { payment_id: pendingRef, status: 'PAID', amount: pending.order.price_amount }, 'not-the-signature');
    const unverified = await paymentWebhook(page, { payment_id: pendingRef, status: 'PAID', amount: pending.order.price_amount });
    const afterUnverified = probe(pendingNumber);

    const countBefore = paidOrder.payment_transactions.length;
    const notificationsBefore = paidOrder.customer_notifications.length;
    const duplicate = await paymentWebhook(page, { payment_id: paidRef, status: 'PAID', amount: paidOrder.order.price_amount });
    const stale = await paymentWebhook(page, { payment_id: paidRef, status: 'EXPIRED', amount: paidOrder.order.price_amount });
    const afterDuplicate = probe(state.retryOrder);

    // Money reaching a cancelled order: the provider's status answer is stubbed PAID.
    const late = artisanResult('komerce:simulate-payment', state.cancelOrder);
    const afterLate = probe(state.cancelOrder);
    const lateWebhook = await paymentWebhook(page, { payment_id: cancelledRef, status: 'PAID', amount: cancelled.order.price_amount });

    const admin = await page.context().browser()!.newPage();
    await loginCpanel(admin);
    await admin.goto('/cpanel/orders/disputes');
    await expect(admin.locator('main')).toContainText(state.cancelOrder);
    await screenshot(admin, 'L1-026-cpanel-disputes');

    saveEvidence('L1-023-026-webhooks.txt', [
        `bad signature:                 HTTP ${badSignature.status} ${badSignature.text}`,
        `PAID for a pending order (sandbox says PENDING): HTTP ${unverified.status} ${unverified.text}; order now ${afterUnverified.order.payment_status}`,
        `duplicate PAID for a paid order: HTTP ${duplicate.status} ${duplicate.text}`,
        `EXPIRED after PAID:            HTTP ${stale.status} ${stale.text}`,
        `paid order after both: payment ${afterDuplicate.order.payment_status}, transactions ${countBefore} -> ${afterDuplicate.payment_transactions.length}, notifications ${notificationsBefore} -> ${afterDuplicate.customer_notifications.length}`,
        `simulate-payment on the cancelled ${state.cancelOrder} (exit ${late.code}):`,
        late.output,
        `PAID webhook for the cancelled order: HTTP ${lateWebhook.status} ${lateWebhook.text}`,
        JSON.stringify({ cancelled_after_late_payment: afterLate.order, notes: afterLate.notes }, null, 2),
    ].join('\n'));

    expect(badSignature.status).toBe(401);
    expect(unverified.status).toBe(503);
    expect(afterUnverified.order.payment_status).toBe('pending');
    expect(duplicate.status).toBe(200);
    expect(stale.status).toBe(200);
    expect(afterDuplicate.order.payment_status).toBe('paid');
    expect(afterDuplicate.payment_transactions.length).toBe(countBefore);
    expect(afterDuplicate.customer_notifications.length).toBe(notificationsBefore);
    expect(late.output).toContain('paid_after_cancel');
    expect(afterLate.order.status).toBe('cancelled');
    expect(afterLate.order.payment_status).not.toBe('paid');
});
