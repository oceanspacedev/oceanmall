import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';

import { addApiCart, adminLogin, apiData, fixture, openCheckout, placeOrder, settingsUpdate, storefrontAddress, warehousePin } from './support';

test('L3-014 cpanel warehouse pin enables a sandbox Delivery tariff', async ({ page, playwright, baseURL }) => {
    const product = fixture('product');
    const customer = fixture('customer');
    await adminLogin(page);
    await warehousePin(page);

    const api = await playwright.request.newContext({ baseURL, extraHTTPHeaders: { Authorization: `Bearer ${customer.token}`, Accept: 'application/json' } });

    try {
        await addApiCart(api, product.id);
        const checkout = await apiData(await api.post('/api/v1/checkout/shipping-address', { data: storefrontAddress() }));
        const delivery = checkout.shipping_rates.filter((rate: { provider: string }) => rate.provider === 'shipping_delivery');
        console.log('L3-014 checkout', JSON.stringify({
            warehouse: fixture('inventory'),
            rates: checkout.shipping_rates.map(({ provider, carrier_code, service_code, amount }: Record<string, unknown>) => ({ provider, carrier_code, service_code, amount })),
            failure: checkout.shipping_rates_failure,
        }));
        expect(delivery.length).toBeGreaterThan(0);
        expect(delivery[0].amount).toBeGreaterThan(0);
        expect(checkout.allocation[0].inventory_id).toBe(product.inventory);
    } finally {
        await api.dispose();
    }
});

test('L3-015 product and variant adjustments record the actor and reason', async ({ page }) => {
    const product = fixture('product', 200000, 0);
    const inventory = fixture('inventory');
    const variantParent = fixture('product', 200000, 0);
    const variant = fixture('variant', variantParent.id);
    const adjustments = [
        { quantity: 10, reason: 'Readiness stock received' },
        { quantity: -3, reason: 'Readiness stock damaged' },
        { quantity: 0, reason: 'Readiness zero refused', warning: /tidak boleh nol/i },
        { quantity: 1, reason: ' ', warning: /wajib diisi/i },
        { quantity: -9999, reason: 'Readiness negative refused', warning: /tidak boleh menjadi negatif|tidak boleh negatif/i },
    ];
    await adminLogin(page);

    for (const row of [
        { type: 'product', id: product.id, url: `/cpanel/products/${product.id}/edit`, tab: /Inventaris|Inventory/i, action: /Tambah stok|Add stock/i },
        { type: 'variant', id: variant.id, url: `/cpanel/products/${variantParent.id}/variants/${variant.id}`, tab: /Inventaris|Inventory/i, action: /^Perbarui$|^Update$/i },
    ]) {
        await page.goto(row.url);
        const tab = page.getByRole('tab', { name: row.tab }).or(page.getByRole('button', { name: row.tab })).first();

        if (row.type === 'product' || await tab.isVisible()) {
            await tab.click();
        }

        for (const adjustment of adjustments) {
            await page.getByRole('button', { name: row.action }).filter({ visible: true }).last().click();
            const modal = page.locator('.fi-modal-window').filter({ visible: true }).last();
            await expect(modal).toBeVisible();
            await modal.locator('.fi-select-input-btn, [role="combobox"]').first().click();
            await page.getByRole('option', { name: inventory.name, exact: true }).filter({ visible: true }).click();
            await modal.getByLabel(/Kuantitas|Jumlah|Quantity/i).fill(String(adjustment.quantity));
            await modal.getByLabel(/Alasan/i).fill(adjustment.reason);
            await settingsUpdate(page, () => modal.getByRole('button', { name: /Kirim|Simpan|Submit|Tambah/i }).last().click());

            if (adjustment.warning) {
                await expect(page.getByText(adjustment.warning).last()).toBeVisible();
            }

            await expect(modal).toBeHidden();
        }

        const history = fixture('history', row.type, row.id);
        const manual = history.filter((entry: { user_id: number | null }) => entry.user_id !== null);
        console.log('L3-015', row.type, JSON.stringify(manual));
        expect(manual.map((entry: { description: string }) => entry.description)).toEqual(['Readiness stock received', 'Readiness stock damaged']);
        // quantity is the signed movement. The on-hand stock is the sum, which stockInventory uses.
        expect(manual.map((entry: { quantity: number }) => entry.quantity)).toEqual([10, -3]);
        expect(manual.reduce((sum: number, entry: { quantity: number }) => sum + entry.quantity, 0)).toBe(7);

        if (row.type === 'product') {
            expect(fixture('stock', row.id, inventory.id)).toBe(7);
        }

        expect(manual[0].user_id).toBe(manual[1].user_id);
    }
});

async function secondWarehouse(page: Page) {
    const name = `L3 Jakarta Warehouse ${Date.now()}`;
    await page.goto('/cpanel/setting/locations/create');
    const form = page.locator('form[wire\\:submit="store"]');
    await form.locator('input[id$=".name"]').fill(name);
    // Blurring the live name field re-renders the form to generate the code.
    await form.locator('input[id$=".name"]').blur();
    await expect(form.locator('input[id$=".code"]')).toHaveValue(name.toLowerCase().replaceAll(' ', '-'));
    await form.locator('input[id$=".email"]').fill(`warehouse-${Date.now()}@example.com`);
    await form.getByRole('button', { name: 'Negara' }).click();
    await page.getByRole('combobox', { name: /Negara/i }).fill('Indonesia');
    await page.getByRole('option', { name: 'Indonesia', exact: true }).click();
    await form.getByRole('spinbutton', { name: 'Prioritas' }).fill('1');
    await form.getByLabel('Alamat Jalan').fill('Jl. Medan Merdeka Selatan No. 3');
    await form.getByLabel('Kota').fill('Jakarta Pusat');
    await form.getByLabel(/Provinsi/i).fill('DKI Jakarta');
    await form.getByLabel('Kode pos').fill('10110');
    await form.locator('input[id$=".latitude"]').fill('-6.218');
    await form.locator('input[id$=".longitude"]').fill('106.846');
    await form.locator('input[id$=".shipping_origins.rajaongkir"]').fill('17601');
    await settingsUpdate(page, () => form.getByRole('button', { name: /simpan|save/i }).click());
    await expect(page).toHaveURL(/\/cpanel\/setting\/locations$/);

    return fixture('inventory-named', name);
}

test('L3-016 warehouse setup persists the country and priority before checkout', async ({ page }) => {
    await adminLogin(page);
    const warehouse = await secondWarehouse(page);
    expect(warehouse.priority).toBe(1);
    expect(warehouse.country.cca2).toBe('ID');
});

test('L3-016 and L3-017 real checkout allocates stock and staff can move a pending shipment', async ({ page, playwright, baseURL }) => {
    await adminLogin(page);
    await warehousePin(page);
    const second = await secondWarehouse(page);
    const product = fixture('product', 200000, 2, second.id);
    const customer = fixture('customer');
    const api = await playwright.request.newContext({ baseURL, extraHTTPHeaders: { Authorization: `Bearer ${customer.token}`, Accept: 'application/json' } });

    try {
        await addApiCart(api, product.id, 4);
        const split = await openCheckout(api);
        expect(split.allocation.map((draft: { inventory_id: number; lines: { qty: number }[] }) => [draft.inventory_id, draft.lines[0].qty])).toEqual([[product.inventory, 2], [second.id, 2]]);
        expect(Object.values(split.shipping_rates_by_shipment).every(rates => Array.isArray(rates) && rates.length > 0)).toBe(true);

        const splitOrder = await placeOrder(api, split);
        const saved = fixture('shipments', splitOrder.order_id);
        expect(saved.map((shipment: { inventory_id: number; lines: { qty: number }[] }) => [shipment.inventory_id, shipment.lines[0].qty])).toEqual([[product.inventory, 2], [second.id, 2]]);
        expect(fixture('stock', product.id, product.inventory)).toBe(0);
        expect(fixture('stock', product.id, second.id)).toBe(1);
        await apiData(await api.post(`/api/v1/orders/${splitOrder.number}/cancel`, { data: { reason: 'Readiness split order complete' } }));
        expect(fixture('stock', product.id, product.inventory)).toBe(2);
        expect(fixture('stock', product.id, second.id)).toBe(3);

        await addApiCart(api, product.id, 2);
        const single = await openCheckout(api);
        expect(single.allocation.map((draft: { inventory_id: number }) => draft.inventory_id)).toEqual([product.inventory]);
        const order = await placeOrder(api, single);
        await page.goto(`/cpanel/orders/${order.order_id}/detail`);
        const reason = `Readiness override ${order.number}`;
        await expect(page.getByRole('button', { name: 'Pindahkan Stok Gudang' })).toBeVisible();
        await page.getByRole('spinbutton', { name: 'Jumlah (Qty)' }).fill('2');
        await page.getByRole('combobox', { name: 'Gudang Tujuan' }).click();
        await page.getByRole('option', { name: second.name, exact: true }).filter({ visible: true }).click();
        await page.getByLabel('Alasan Override (Opsional)').fill(reason);
        await settingsUpdate(page, () => page.getByRole('button', { name: 'Pindahkan Stok Gudang' }).click());
        await expect(page.getByText(reason, { exact: false }).last()).toBeVisible();

        expect(fixture('shipments', order.order_id).map((shipment: { inventory_id: number }) => shipment.inventory_id)).toEqual([second.id]);
        expect(fixture('stock', product.id, product.inventory)).toBe(2);
        expect(fixture('stock', product.id, second.id)).toBe(1);
        const logs = fixture('override-logs', order.order_id);
        expect(logs).toHaveLength(1);
        expect(logs[0].payload.reason).toBe(reason);
        expect(logs[0].user_id).toBeTruthy();
        expect(logs[0].actor.email).toBe('admin@oceanmall.test');
        await page.goto('/cpanel/orders/allocation-logs');
        await expect(page.getByText(reason, { exact: false }).first()).toBeVisible();
        console.log('L3-016, L3-017', JSON.stringify({ splitOrder: splitOrder.number, overrideOrder: order.number, warehouseIds: [product.inventory, second.id], reason }));
    } finally {
        await api.dispose();
    }
});
