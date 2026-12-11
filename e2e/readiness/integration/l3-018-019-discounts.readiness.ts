import { expect, test } from '@playwright/test';
import type { APIRequestContext, Page } from '@playwright/test';

import { addApiCart, addWebCart, adminLogin, apiData, customerLogin, inertiaProps, openCheckout, placeOrder, settingsUpdate } from '../l3/support';
import { evidence, fixture } from './support';

/**
 * L3-018 (15% code) and L3-019 (fixed Rp 25.000 code): each code is created in /cpanel/discounts,
 * then applied on the web cart and the API cart. L3-018 also places an unpaid order (sandbox VA)
 * and cancels it. The codes are switched off at the end.
 */

const today = new Date().toLocaleDateString('id-ID', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric', timeZone: 'Asia/Jakarta' });

async function createDiscount(page: Page, type: 'Percentage' | 'Fixed amount', code: string, value: number): Promise<Date> {
    await page.goto('/cpanel/discounts');
    await page.getByRole('button', { name: 'diskon Baru' }).click();
    await page.getByRole('radio', { name: type }).check();
    await page.locator('#form\\.code').fill(code);
    await page.locator('#form\\.value').fill(String(value));
    const visible = page.getByRole('switch', { name: 'Visibilitas' });

    if (await visible.getAttribute('aria-checked') !== 'true') {
        await visible.click();
    }

    // The form refuses a start before now: start the code at the next whole minute + 1 (Asia/Jakarta).
    const start = new Date(Math.ceil(Date.now() / 60_000) * 60_000 + 60_000);
    const [hour, minute] = start.toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit', hour12: false, timeZone: 'Asia/Jakarta' }).split(':');
    await page.getByRole('combobox', { name: 'Tanggal mulai (required)' }).click();
    const picker = page.getByRole('dialog', { name: 'Tanggal mulai' });
    await picker.getByRole('gridcell', { name: today, exact: true }).click();
    await picker.getByRole('spinbutton', { name: 'Jam' }).fill(String(Number(hour)));
    await picker.getByRole('spinbutton', { name: 'Menit' }).fill(String(Number(minute)));
    await page.getByRole('heading', { name: 'diskon Baru' }).click();
    await page.getByRole('radio', { name: 'Entire order' }).check();
    await page.getByRole('radio', { name: 'Everyone' }).check();
    await page.getByRole('radio', { name: 'None' }).check();
    await settingsUpdate(page, () => page.getByRole('button', { name: 'Simpan', exact: true }).filter({ visible: true }).last().click());
    await expect(page.getByRole('cell', { name: code, exact: true })).toBeVisible();

    return start;
}

async function untilActive(page: Page, start: Date): Promise<void> {
    await page.waitForTimeout(Math.max(0, start.getTime() - Date.now() + 2_000));
}

async function webCartWith(page: Page, code: string) {
    await page.goto('/cart');
    await page.getByPlaceholder('Masukkan kode').fill(code);
    await page.getByRole('button', { name: 'Terapkan', exact: true }).click();
    await expect(page.getByText(code, { exact: true }).first()).toBeVisible();

    return (await inertiaProps(page, '/cart')).cartContext;
}

async function apiCartWith(api: APIRequestContext, code: string) {
    return (await apiData(await api.post('/api/v1/cart/coupon', { data: { code } }))).totals;
}

function apiClient(playwright: { request: { newContext: (options: object) => Promise<APIRequestContext> } }, baseURL: string | undefined, token: string) {
    return playwright.request.newContext({ baseURL, extraHTTPHeaders: { Authorization: `Bearer ${token}`, Accept: 'application/json' } });
}

test('L3-018 a 15% code is exact to the rupiah on web and API, counts on order and is given back on unpaid cancel', async ({ page, browser, playwright, baseURL }) => {
    test.setTimeout(300_000);
    const log = 'l3-018-percentage-discount.txt';
    const code = `FV15${Date.now().toString(36).toUpperCase()}`;
    const price = 123457;
    const expected = Math.round(price * 0.15);
    evidence(log, `# L3-018 run ${new Date().toISOString()}: code ${code}, product price ${price}, 15% = ${price * 0.15}`);
    await adminLogin(page);

    try {
        const start = await createDiscount(page, 'Percentage', code, 15);
        const created = fixture('discount', code);
        evidence(log, `created in /cpanel/discounts: ${JSON.stringify(created)}`);
        await untilActive(page, start);
        expect(created).toMatchObject({ type: 'percentage', value: 15, total_use: 0, is_active: true, apply_to: 'order', eligibility: 'everyone', min_required: 'none' });

        const product = fixture('product', price, 10);
        const webCustomer = fixture('customer');
        const context = await browser.newContext({ baseURL });
        const shop = await context.newPage();

        try {
            await customerLogin(shop, webCustomer.email);
            await addWebCart(shop, product);
            const cart = await webCartWith(shop, code);
            const checkout = (await inertiaProps(shop, '/checkout')).cartContext;
            evidence(log, `web cart: ${JSON.stringify({ subtotal: cart.subtotal, discountTotal: cart.discountTotal, total: cart.total })}; web checkout: ${JSON.stringify({ discountTotal: checkout.discountTotal, total: checkout.total })}`);
            expect(cart.discountTotal).toBe(expected);
            expect(checkout.discountTotal).toBe(expected);
        } finally {
            await context.close();
        }

        const apiCustomer = fixture('customer');
        const api = await apiClient(playwright, baseURL, apiCustomer.token);

        try {
            await addApiCart(api, product.id);
            const totals = await apiCartWith(api, code);
            evidence(log, `API cart totals: ${JSON.stringify(totals)}`);
            expect(totals.discount).toBe(expected);

            const quoted = await openCheckout(api);
            evidence(log, `API checkout cart totals: ${JSON.stringify(quoted.cart?.totals ?? quoted.totals ?? null)}`);
            const placed = await placeOrder(api, quoted);
            const order = fixture('order', placed.number);
            const used = fixture('discount', code);
            evidence(log, `order ${placed.number}: ${JSON.stringify({ price_amount: order.price_amount, discount_id: order.discount_id, discount_code: order.discount_code, discount_type: order.discount_type, discount_value_at_apply: order.discount_value_at_apply, payment_status: order.payment_status })}; total_use=${used.total_use}`);
            expect(order.discount_code).toBe(code);
            expect(order.discount_id).toBe(created.id);
            expect(used.total_use).toBe(1);
            const shipping = placed.shipping_total ?? quoted.shipping_rates[0].amount;
            evidence(log, `order total check: lines ${price} - discount ${expected} + shipping ${shipping} = ${price - expected + shipping}, order price_amount ${order.price_amount}`);
            expect(order.price_amount).toBe(price - expected + shipping);

            await apiData(await api.post(`/api/v1/orders/${placed.number}/cancel`, { data: { reason: 'L3-018 release check' } }));
            const cancelled = fixture('order', placed.number);
            const released = fixture('discount', code);
            evidence(log, `after unpaid cancel: ${JSON.stringify({ status: cancelled.status, discount_id: cancelled.discount_id, released_discount_id: cancelled.metadata?.released_discount_id ?? null })}; total_use=${released.total_use}`);
            expect(cancelled.status).toBe('cancelled');
            expect(released.total_use).toBe(0);
            expect(cancelled.discount_id).toBeNull();
            expect(cancelled.metadata?.released_discount_id).toBe(created.id);
        } finally {
            await api.dispose();
        }
    } finally {
        fixture('discount-deactivate', code);
        evidence(log, `${code} switched off`);
    }
});

test('L3-019 a fixed Rp 25.000 code is stored as 25000 and capped at the cart subtotal', async ({ page, browser, playwright, baseURL }) => {
    test.setTimeout(300_000);
    const log = 'l3-019-fixed-discount.txt';
    const code = `FV25K${Date.now().toString(36).toUpperCase()}`;
    evidence(log, `# L3-019 run ${new Date().toISOString()}: code ${code}`);
    await adminLogin(page);

    try {
        const start = await createDiscount(page, 'Fixed amount', code, 25000);
        const created = fixture('discount', code);
        evidence(log, `created in /cpanel/discounts with value 25000: ${JSON.stringify(created)}`);
        expect(created.type).toBe('fixed_amount');
        expect(created.value).toBe(25000);
        await page.goto('/cpanel/discounts');
        const row = page.getByRole('row').filter({ hasText: code });
        evidence(log, `discount list row: ${(await row.innerText()).replace(/\s+/g, ' ').trim()}`);
        await untilActive(page, start);

        for (const [price, expected] of [[100000, 25000], [10000, 10000]] as const) {
            const product = fixture('product', price, 10);
            const webCustomer = fixture('customer');
            const context = await browser.newContext({ baseURL });
            const shop = await context.newPage();

            try {
                await customerLogin(shop, webCustomer.email);
                await addWebCart(shop, product);
                const cart = await webCartWith(shop, code);
                evidence(log, `web cart, subtotal ${price}: ${JSON.stringify({ subtotal: cart.subtotal, discountTotal: cart.discountTotal, total: cart.total })}`);
                expect(cart.discountTotal).toBe(expected);
                expect(cart.total).toBeGreaterThanOrEqual(0);
            } finally {
                await context.close();
            }

            const apiCustomer = fixture('customer');
            const api = await apiClient(playwright, baseURL, apiCustomer.token);

            try {
                await addApiCart(api, product.id);
                const totals = await apiCartWith(api, code);
                evidence(log, `API cart, subtotal ${price}: ${JSON.stringify(totals)}`);
                expect(totals.discount).toBe(expected);
                expect(totals.total).toBeGreaterThanOrEqual(0);
            } finally {
                await api.dispose();
            }
        }
    } finally {
        fixture('discount-deactivate', code);
        evidence(log, `${code} switched off`);
    }
});
