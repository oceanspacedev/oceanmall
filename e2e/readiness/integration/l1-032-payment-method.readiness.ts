import { expect, test } from '@playwright/test';

import { addApiCart, apiData, customerLogin, openCheckout, placeOrder } from '../l3/support';
import { evidence, fixture } from './support';

/**
 * L1-032: an unpaid order offers no change of payment method on web or API (Q-L1-2).
 * Pay-again keeps the order's method even when a request names another one.
 * The sandbox Payment API issues the VA; nothing is paid.
 */

const log = 'l1-032-payment-method.txt';

test('L1-032 an unpaid order offers no change of payment method', async ({ page, playwright, baseURL }) => {
    test.setTimeout(240_000);
    evidence(log, `# L1-032 run ${new Date().toISOString()}`);
    const customer = fixture('customer');
    const product = fixture('product', 130000, 5);
    const api = await playwright.request.newContext({ baseURL, extraHTTPHeaders: { Authorization: `Bearer ${customer.token}`, Accept: 'application/json' } });

    try {
        await addApiCart(api, product.id);
        const checkout = await openCheckout(api);
        const placed = await placeOrder(api, checkout);
        const before = fixture('order', placed.number);
        const other = checkout.payment_methods.find((method: { id: number; driver: string }) => method.id !== before.payment_method_id && method.driver === 'komerce');
        expect(other).toBeDefined();
        evidence(log, `order ${placed.number}: payment_method_id=${before.payment_method_id} payment_status=${before.payment_status}; other method offered at checkout: ${other.id}`);

        const detail = await apiData(await api.get(`/api/v1/orders/${placed.number}`));
        const keys = Object.keys(detail).filter(key => /method|payment|action|can_/i.test(key));
        evidence(log, `API GET /api/v1/orders/${placed.number} payment-related keys: ${JSON.stringify(keys)}`);
        expect(JSON.stringify(detail)).not.toMatch(/change_payment|switch_payment|payment_methods_available|can_change_method/i);

        for (const [method, path] of [['PATCH', `/api/v1/orders/${placed.number}`], ['PUT', `/api/v1/orders/${placed.number}/payment-method`], ['POST', `/api/v1/orders/${placed.number}/payment-method`]] as const) {
            const response = await api.fetch(path, { method, data: { payment_method_id: other.id } });
            evidence(log, `API ${method} ${path} -> ${response.status()}`);
            expect([404, 405]).toContain(response.status());
        }

        const retry = await api.post(`/api/v1/orders/${placed.number}/retry-payment`, { data: { payment_method_id: other.id } });
        evidence(log, `API POST retry-payment naming method ${other.id} -> ${retry.status()}`);
        expect(fixture('order', placed.number).payment_method_id).toBe(before.payment_method_id);
        evidence(log, `after API retry: payment_method_id still ${before.payment_method_id}`);

        await customerLogin(page, customer.email);
        await page.goto(`/account/orders/${placed.order_id}`);
        await expect(page.locator('main')).toContainText(placed.number);
        const controls = await page.locator('main').getByRole('button').allInnerTexts();
        evidence(log, `web /account/orders/${placed.order_id} buttons: ${JSON.stringify(controls.map(text => text.trim()).filter(Boolean))}`);
        await expect(page.locator('main').getByText(/ganti metode|ubah metode|pilih metode lain|metode lain|change payment/i)).toHaveCount(0);
        await expect(page.locator('main select, main [role="radiogroup"]')).toHaveCount(0);

        const xsrf = (await page.context().cookies()).find(cookie => cookie.name === 'XSRF-TOKEN')?.value ?? '';
        const webRetry = await page.request.post(`/account/orders/${placed.order_id}/retry-payment`, {
            data: { payment_method_id: other.id },
            headers: { 'X-XSRF-TOKEN': decodeURIComponent(xsrf), Accept: 'text/html' },
            maxRedirects: 0,
        });
        evidence(log, `web POST retry-payment naming method ${other.id} -> ${webRetry.status()}`);
        expect(fixture('order', placed.number).payment_method_id).toBe(before.payment_method_id);
        evidence(log, `after web retry: payment_method_id still ${before.payment_method_id}; transactions ${JSON.stringify(fixture('order', placed.number).transactions)}`);

        await apiData(await api.post(`/api/v1/orders/${placed.number}/cancel`, { data: { reason: 'L1-032 cleanup' } }));
        evidence(log, `cleanup: ${placed.number} cancelled by the customer`);
    } finally {
        await api.dispose();
    }
});
