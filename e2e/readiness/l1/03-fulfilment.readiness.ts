import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
import {
    customerPassword,
    loginCpanel,
    loginCustomer,
    php,
    probe,
    readState,
    saveEvidence,
    screenshot,
} from './helpers';

/**
 * The paid BCA VA order of 02-va-order, booked with Komerce Delivery (L1-009),
 * through the warehouse and admin screens (L1-010), tracking and delivery
 * (L1-011), the customer's confirmation (L1-012), the review (L1-013) and
 * the finance records (L1-014). Money: 406.000 goods, OCEAN10 40.600,
 * shipping 11.000, total 376.400, PPN included 36.210.
 */
test.describe.configure({ mode: 'serial' });

const state = readState();
const number = state.vaOrder;
const orderId = Number(number.slice(-6));

async function orderDetail(page: Page): Promise<string> {
    await page.goto(`/cpanel/orders/${orderId}/detail`);
    await expect(page.getByRole('heading', { name: number })).toBeVisible();
    await expect(page.getByRole('heading', { name: 'Ringkasan pesanan' })).toBeVisible();

    // Money is formatted with non-breaking spaces.
    return (await page.locator('main').innerText()).replace(/\u00a0/g, ' ');
}

test('L1-009/010 the paid order is booked with Komerce and staff see it in cpanel', async ({ page }) => {
    const booked = probe(number);
    const shipment = booked.shipments[0];
    const komerce = (shipment.metadata?.komerce ?? {}) as Record<string, unknown>;
    expect(booked.order.payment_status).toBe('paid');
    expect(shipment.awb).toBeTruthy();
    expect(String(komerce.order_no)).toMatch(/^KOM/);

    await loginCpanel(page);
    const text = await orderDetail(page);
    await screenshot(page, 'L1-010-cpanel-order-detail');

    for (const fragment of ['Rp 406.000', '-Rp 40.600', 'Rp 11.000', 'Rp 36.210', 'Rp 376.400', String(shipment.awb), String(komerce.order_no), 'INV-']) {
        expect(text).toContain(fragment);
    }

    const label = await page.request.get(`/cpanel/orders/${orderId}/fulfillment/label`);
    expect(label.status()).toBe(200);
    expect(label.headers()['content-type']).toContain('pdf');

    const slip = await page.request.get(`/cpanel/orders/${orderId}/packing-slip`);
    expect(slip.status()).toBe(200);
    expect(await slip.text()).toContain(number);

    await page.goto('/cpanel/orders/shipments');
    await expect(page.locator('main')).toContainText(number);
    await screenshot(page, 'L1-010-cpanel-shipments');

    saveEvidence('L1-010-cpanel.txt', [
        `order detail (${number}):`,
        text,
        `label: HTTP ${label.status()} ${label.headers()['content-type']} ${(await label.body()).length} bytes`,
        `packing slip: HTTP ${slip.status()}`,
    ].join('\n'));
});

test('L1-011 tracking is read from Komerce and the parcel reaches delivered', async ({ page, browser }) => {
    await loginCustomer(page, state.vaCustomer, customerPassword);
    await page.goto(`/account/orders/${orderId}`);
    const track = page.waitForResponse((r) => r.url().includes('/track') && r.request().method() === 'POST');
    await page.getByRole('button', { name: 'Lacak paket' }).click();
    const trackStatus = (await track).status();
    await page.waitForTimeout(1500);
    await screenshot(page, 'L1-011-customer-track');
    const afterTrack = probe(number);

    // Komerce cannot reach a laptop: the delivery webhook is replayed locally. It only
    // asks the app to read the parcel back from the Komerce sandbox.
    const komerce = (afterTrack.shipments[0].metadata?.komerce ?? {}) as Record<string, unknown>;
    const webhook = await page.request.post('/webhooks/komerce/delivery', {
        data: { order_no: komerce.order_no, cnote: afterTrack.shipments[0].awb, status: 'Diterima' },
    });

    // The sandbox courier never moves the parcel: the cpanel courier simulator
    // (local and testing environments only) scans pickup and delivery.
    const admin = await browser.newPage();
    await loginCpanel(admin);
    await orderDetail(admin);

    for (const step of [/Kurir Scan Jemput/, /Kurir Scan Selesai Antar/]) {
        const button = admin.getByRole('button', { name: step });

        // A rerun finds the parcel already delivered: the simulator is gone.
        if (await button.isVisible().catch(() => false)) {
            await button.click();
            await admin.waitForLoadState('networkidle');
        }
    }

    await expect(admin.locator('main')).toContainText(/Terkirim|Delivered|Diterima/);
    await screenshot(admin, 'L1-011-cpanel-delivered');
    const delivered = probe(number);

    saveEvidence('L1-011-tracking.txt', [
        `customer track: HTTP ${trackStatus}`,
        `shipment after track: ${JSON.stringify(afterTrack.shipments[0], null, 2)}`,
        `delivery webhook replay: HTTP ${webhook.status()} ${await webhook.text()}`,
        `after courier simulator: ${JSON.stringify({ order: delivered.order, shipments: delivered.shipments, notifications: delivered.customer_notifications, mail: delivered.mail }, null, 2)}`,
    ].join('\n'));

    expect(trackStatus).toBeLessThan(400);
    // The sandbox track API answers 400 "invalid cnote/airway bill" for its own AWBs:
    // the webhook then asks Komerce to deliver it again (503 lookup_failed).
    expect([200, 503]).toContain(webhook.status());
    expect(delivered.customer_notifications.map((n) => n.kind)).toContain('delivered');
});

test('L1-012/013 the customer confirms receipt and reviews a product', async ({ page, browser }) => {
    await loginCustomer(page, state.vaCustomer, customerPassword);
    await page.goto(`/account/orders/${orderId}`);
    const confirm = page.getByRole('button', { name: 'Tandai sudah diterima' });

    if (await confirm.isVisible().catch(() => false)) {
        await confirm.click();
    }

    await expect(page.locator('main')).toContainText(/pesanan selesai/i);
    await screenshot(page, 'L1-012-confirmed');
    const completed = probe(number);
    expect(completed.order.status).toBe('completed');

    await page.goto('/shop/minimo-kabel-data-4-in-1-240w-crossbody-lanyard-dsf04');
    const content = page.locator('#review-content');

    // One review per purchase: a rerun finds the form gone.
    if (await content.isVisible().catch(() => false)) {
        await content.fill('Kabelnya kuat dan pengiriman cepat. Pesanan uji lane L1.');
        await page.getByRole('button', { name: 'Kirim ulasan' }).click();
        await expect(page.locator('main')).toContainText(/terima kasih|menunggu|moderasi|ulasan/i);
        await screenshot(page, 'L1-013-review-sent');
    }

    const admin = await browser.newPage();
    await loginCpanel(admin);
    await admin.goto('/cpanel/reviews');
    await expect(admin.locator('main')).toContainText('Kabelnya kuat');
    await screenshot(admin, 'L1-013-cpanel-reviews');

    // Staff approve every pending review; the product page then shows them.
    const pending = admin.getByRole('row').filter({ hasText: 'Tertunda' });

    while ((await pending.count()) > 0) {
        await pending.first().getByRole('button', { name: 'Lihat' }).click();
        const approve = admin.getByRole('button', { name: 'Perbarui' });
        await expect(approve).toBeVisible({ timeout: 15_000 });
        await approve.click();
        await admin.waitForLoadState('networkidle');
        await admin.goto('/cpanel/reviews');
    }

    await screenshot(admin, 'L1-013-cpanel-review-approved');
    await page.goto('/shop/minimo-kabel-data-4-in-1-240w-crossbody-lanyard-dsf04');
    await expect(page.locator('main')).toContainText('Pesanan uji lane L1');
    await screenshot(page, 'L1-013-review-on-product');

    saveEvidence('L1-012-confirmed.txt', JSON.stringify({ order: completed.order, notifications: completed.customer_notifications, mail: completed.mail }, null, 2));
});

test('L1-014 finance sees the paid order with the same money', async ({ page }) => {
    await loginCpanel(page);
    await page.goto('/cpanel/reports/finance');
    await screenshot(page, 'L1-014-finance');
    const exports: string[] = [];

    for (const tab of ['margin', 'ppn', 'promo', 'settlement']) {
        const csv = await page.request.get(`/cpanel/reports/finance/export?tab=${tab}&format=csv`);
        expect(csv.status()).toBe(200);
        exports.push(`--- ${tab} ---\n${await csv.text()}`);
    }

    saveEvidence('L1-014-finance-exports.txt', exports.join('\n'));
    const ppn = exports[1].split('\n').find((line) => line.includes(number)) ?? '';
    expect(ppn).toContain('376400');

    // L1-017: the same order's money in every place it lands.
    const order = probe(number);
    const cpanel = await orderDetail(page);
    const invoice = (await page.request.get(`/cpanel/orders/${orderId}/invoice`).then((r) => r.text()))
        .replace(/<[^>]+>/g, ' ').replace(/&nbsp;|\u00a0/g, ' ').replace(/\s+/g, ' ');
    const pick = (text: string, label: string) => (new RegExp(`${label}[^R]*(-?Rp\\s?[\\d.]+)`).exec(text) ?? [])[1] ?? '(not shown)';
    saveEvidence('L1-017-money.txt', [
        `order ${number}: hand-computed 2 x 104.000 + 198.000 = 406.000, OCEAN10 40.600, shipping 11.000, total 376.400, PPN included (goods) 365.400 x 11/111 = 36.210`,
        `order row:      price_amount ${order.order.price_amount}, tax_amount ${String(order.order.tax_amount)}, items ${order.money_check.items_subtotal}, discount ${order.money_check.items_discount}, shipments ${order.money_check.shipments_cost}`,
        `cpanel detail:  subtotal ${pick(cpanel, 'Subtotal')}, discount ${pick(cpanel, 'Diskon')}, shipping ${pick(cpanel, 'Pengiriman')}, tax ${pick(cpanel, 'Pajak')}, total ${pick(cpanel, 'Total')}`,
        `staff invoice:  ${(/Subtotal Produk.{0,200}/.exec(invoice) ?? ['(not found)'])[0]}`,
        `finance margin: ${exports[0].split('\n').find((line) => line.includes(number)) ?? '(none)'}`,
        `finance PPN:    ${ppn}`,
        '--- Komerce Store Order money (payload the booking job builds) ---',
        php('store-order-payload.php', number),
        '--- storefront checkout and success page: see L1-007-va-order.txt ---',
    ].join('\n'));
});
