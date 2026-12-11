import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';

import { checkoutSummary, chooseRate, fillNewAddress, jakartaAddress, rupiah } from '../l1/helpers';
import { addApiCart, addWebCart, adminLogin, apiData, customerLogin, inertiaProps, openCheckout, placeOrder, settingsUpdate } from '../l3/support';
import { evidence, fixture } from './support';

/**
 * L3-027: PPN 11% inclusive (seeded) and exclusive (switched in /cpanel/setting/taxes), on the cart
 * before an address, on addressed web and API checkout, and on an order placed in exclusive mode
 * (sandbox VA, cancelled at the end). The zone is put back as it was found.
 */

const log = 'l3-027-tax-modes.txt';
const price = 111000;

async function setTaxMode(page: Page, taxZone: number, inclusive: boolean): Promise<void> {
    await page.goto(`/cpanel/setting/taxes?tax-zone=${taxZone}`);
    const zoneHeader = page.getByRole('heading', { name: 'Indonesia', exact: true }).locator('xpath=ancestor::div[contains(@class,"justify-between")][1]');
    await zoneHeader.getByRole('button').first().click();
    const toggle = page.getByRole('switch', { name: 'Termasuk pajak' });
    await expect(toggle).toBeVisible();

    if (await toggle.getAttribute('aria-checked') !== String(inclusive)) {
        await toggle.click();
    }

    await settingsUpdate(page, () => page.getByRole('button', { name: /simpan|save/i }).filter({ visible: true }).last().click());
    await expect.poll(() => fixture('tax-zone').is_tax_inclusive).toBe(inclusive);
}

async function webCheckout(shop: Page, label: string) {
    await shop.goto('/checkout');
    const props = await inertiaProps(shop, '/checkout');
    const summary = await checkoutSummary(shop);
    evidence(log, `${label} web checkout: tax_label="${props.shop.tax_label}" cartContext=${JSON.stringify({ subtotal: props.cartContext.subtotal, taxTotal: props.cartContext.taxTotal, total: props.cartContext.total })} summary=${JSON.stringify(summary)}`);

    return { props, summary };
}

test('L3-027 PPN inclusive and exclusive on cart, addressed checkout and order', async ({ page, browser, playwright, baseURL }) => {
    test.setTimeout(420_000);
    evidence(log, `# L3-027 run ${new Date().toISOString()}: product ${price}, PPN 11%`);
    const zone = fixture('tax-zone');
    evidence(log, `tax zone before: ${JSON.stringify(zone)}`);
    expect(zone.is_tax_inclusive).toBe(true);
    const product = fixture('product', price, 10);
    const webCustomer = fixture('customer');
    const apiCustomer = fixture('customer');
    const context = await browser.newContext({ baseURL });
    const shop = await context.newPage();
    const api = await playwright.request.newContext({ baseURL, extraHTTPHeaders: { Authorization: `Bearer ${apiCustomer.token}`, Accept: 'application/json' } });
    await adminLogin(page);

    try {
        // Inclusive: 111000 holds 11000 PPN (111000 x 11 / 111).
        await customerLogin(shop, webCustomer.email);
        await addWebCart(shop, product);
        const cartIn = await inertiaProps(shop, '/cart');
        evidence(log, `inclusive cart before address: tax_label="${cartIn.shop.tax_label}" ${JSON.stringify({ subtotal: cartIn.cartContext.subtotal, taxTotal: cartIn.cartContext.taxTotal, total: cartIn.cartContext.total })}`);
        await shop.goto('/checkout');
        await fillNewAddress(shop, jakartaAddress);
        await chooseRate(shop, 'J&T Express - EZ');
        const webIn = await webCheckout(shop, 'inclusive');
        const shipping = rupiah(webIn.summary['Ongkir']);
        expect(webIn.props.cartContext.total).toBe(price);
        expect(webIn.props.cartContext.taxTotal).toBe(11000);
        expect(rupiah(webIn.summary['Pajak'])).toBe(11000);
        expect(rupiah(Object.entries(webIn.summary).find(([term]) => /^Total/.test(term))?.[1] ?? '')).toBe(price + shipping);
        expect(Object.keys(webIn.summary).find((term) => /^Total/.test(term))).toBe('Total termasuk pajak');

        await addApiCart(api, product.id);
        const apiIn = (await openCheckout(api)).cart.totals;
        evidence(log, `inclusive API checkout cart totals: ${JSON.stringify(apiIn)}`);
        expect(apiIn).toMatchObject({ subtotal: price, tax: 11000, tax_inclusive: true, total: price });

        // Exclusive: 111000 + 11% = 123210.
        await setTaxMode(page, zone.id, false);
        evidence(log, `tax zone switched in /cpanel/setting/taxes: ${JSON.stringify(fixture('tax-zone'))}`);

        const cartEx = await inertiaProps(shop, '/cart');
        evidence(log, `exclusive cart page (web session has an address): tax_label="${cartEx.shop.tax_label}" ${JSON.stringify({ subtotal: cartEx.cartContext.subtotal, taxTotal: cartEx.cartContext.taxTotal, total: cartEx.cartContext.total })}`);
        const webEx = await webCheckout(shop, 'exclusive');
        expect(webEx.props.shop.tax_label).toBe('belum pajak');
        expect(webEx.props.cartContext.taxTotal).toBe(12210);
        expect(webEx.props.cartContext.total).toBe(123210);
        expect(rupiah(webEx.summary['Pajak'])).toBe(12210);
        const webExShipping = rupiah(webEx.summary['Ongkir'] ?? '0');
        expect(rupiah(Object.entries(webEx.summary).find(([term]) => /^Total/.test(term))?.[1] ?? '')).toBe(123210 + webExShipping);
        // D-FV-001: the total holds the added PPN, so it is not "belum pajak".
        expect(Object.keys(webEx.summary).find((term) => /^Total/.test(term))).toBe('Total termasuk pajak');

        const apiEx = (await apiData(await api.get('/api/v1/checkout'))).cart.totals;
        evidence(log, `exclusive API checkout cart totals: ${JSON.stringify(apiEx)}`);
        expect(apiEx).toMatchObject({ subtotal: price, tax: 12210, tax_inclusive: false, total: 123210 });

        const fresh = fixture('customer');
        const freshApi = await playwright.request.newContext({ baseURL, extraHTTPHeaders: { Authorization: `Bearer ${fresh.token}`, Accept: 'application/json' } });

        try {
            await addApiCart(freshApi, product.id);
            const before = (await apiData(await freshApi.get('/api/v1/cart'))).totals;
            evidence(log, `exclusive API cart before an address (D-L3-011): ${JSON.stringify(before)}`);
        } finally {
            await freshApi.dispose();
        }

        const quoted = await openCheckout(api);
        const placed = await placeOrder(api, quoted);
        const order = fixture('order', placed.number);
        const apiShipping = quoted.shipping_rates[0].amount;
        evidence(log, `exclusive order ${placed.number}: price_amount ${order.price_amount}, expected 123210 + shipping ${apiShipping} = ${123210 + apiShipping}; transactions ${JSON.stringify(order.transactions)}`);
        expect(order.price_amount).toBe(123210 + apiShipping);
        expect(order.transactions[0]?.amount).toBe(order.price_amount);
        await apiData(await api.post(`/api/v1/orders/${placed.number}/cancel`, { data: { reason: 'L3-027 cleanup' } }));
        evidence(log, `cleanup: ${placed.number} cancelled`);
    } finally {
        await setTaxMode(page, zone.id, zone.is_tax_inclusive);
        evidence(log, `tax zone restored: ${JSON.stringify(fixture('tax-zone'))}`);
        await api.dispose();
        await context.close();
    }
});
