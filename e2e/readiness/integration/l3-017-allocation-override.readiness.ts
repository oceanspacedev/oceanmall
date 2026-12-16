import { expect, test } from '@playwright/test';
import type { APIResponse, BrowserContext, Page } from '@playwright/test';

import { addApiCart, adminLogin, openCheckout, placeOrder, settingsUpdate } from '../l3/support';
import { evidence, fixture } from './support';

/**
 * L3-017: a real sandbox order ships from the default warehouse (WH1). Staff move it to the
 * second warehouse (WH2) through POST /cpanel/orders/{order}/fulfillment/override-allocation,
 * then back through the OrderAllocationOverride card. Checked: refusal on short WH2 stock, a
 * manager without orders.override_allocation, and a parcel with an AWB or a label; the stock on
 * both sides; the shipment rows; the shipping variance an already-paying order records instead of
 * a new total; and the audit rows on /cpanel/orders/allocation-logs. The order is cancelled at the
 * end so its stock goes back.
 */

const log = 'l3-017-allocation-override.txt';

type Shipment = { id: number; inventory_id: number; status: string; awb: string | null; cost: number; service_code?: string | null; lines: { qty: number; purchasable_type: string; purchasable_id: number }[] };

async function override(page: Page, orderId: number, body: Record<string, unknown>): Promise<APIResponse> {
    const xsrf = (await page.context().cookies()).find(cookie => cookie.name === 'XSRF-TOKEN')?.value ?? '';

    return page.request.post(`/cpanel/orders/${orderId}/fulfillment/override-allocation`, {
        data: body,
        headers: { Accept: 'application/json', 'X-XSRF-TOKEN': decodeURIComponent(xsrf) },
        maxRedirects: 0,
    });
}

async function refusal(response: APIResponse): Promise<string> {
    const text = await response.text();

    try {
        return `${response.status()} ${JSON.stringify((JSON.parse(text) as { errors?: unknown }).errors ?? JSON.parse(text))}`;
    } catch {
        return `${response.status()} ${text.slice(0, 120)}`;
    }
}

function shipments(orderId: number): Shipment[] {
    return fixture('shipments', orderId);
}

function shippingTotal(rows: Shipment[]): number {
    return rows.filter(row => row.status !== 'cancelled').reduce((sum, row) => sum + Number(row.cost), 0);
}

test('L3-017 allocation override over HTTP and the cpanel card, with its guards and audit', async ({ page, browser, playwright, baseURL }) => {
    test.setTimeout(300_000);
    const [wh1, wh2] = fixture('inventories') as { id: number; name: string }[];
    const product = fixture('product', 150000, 5);
    fixture('stock-add', product.id, wh2.id, 1);
    const customer = fixture('customer');
    evidence(log, `# L3-017 run ${new Date().toISOString()}: product ${product.id}, WH1 ${wh1.id} "${wh1.name}", WH2 ${wh2.id} "${wh2.name}", stock WH1=5 WH2=1`);

    const api = await playwright.request.newContext({ baseURL, extraHTTPHeaders: { Authorization: `Bearer ${customer.token}`, Accept: 'application/json' } });
    const contexts: BrowserContext[] = [];
    const manager = fixture('staff', 'manager');
    const panelManager = fixture('staff', 'manager', 'access_dashboard,browse_orders,read_orders,edit_orders,orders.fulfill');

    try {
        await addApiCart(api, product.id, 2);
        const checkout = await openCheckout(api);
        expect(checkout.allocation.map((draft: { inventory_id: number }) => draft.inventory_id)).toEqual([wh1.id]);
        const placed = await placeOrder(api, checkout);
        const before = fixture('order', placed.number);
        const original = shipments(before.id);
        evidence(log, `order ${placed.number} (id ${before.id}) price_amount ${before.price_amount}, payment ${before.payment_status}, transactions ${JSON.stringify(before.transactions.map((row: { status: string }) => row.status))}; shipments ${JSON.stringify(original.map(row => [row.id, row.inventory_id, row.status, row.cost, row.lines.map(line => line.qty)]))}; stock WH1=${fixture('stock', product.id, wh1.id)} WH2=${fixture('stock', product.id, wh2.id)}`);
        expect(original.map(row => [row.inventory_id, row.lines[0].qty])).toEqual([[wh1.id, 2]]);
        expect(fixture('stock', product.id, wh1.id)).toBe(3);
        const move = { purchasable_type: original[0].lines[0].purchasable_type, purchasable_id: product.id, qty: 2, from_inventory_id: wh1.id, to_inventory_id: wh2.id };

        await adminLogin(page);

        const short = await override(page, before.id, { moves: [move], reason: 'short stock' });
        evidence(log, `admin POST move 2 to WH2 holding 1 -> ${await refusal(short)}; WH1=${fixture('stock', product.id, wh1.id)} WH2=${fixture('stock', product.id, wh2.id)}`);
        expect(short.status()).toBe(422);
        expect(await short.text()).toContain('does not have enough stock');
        expect(fixture('stock', product.id, wh2.id)).toBe(1);
        expect(shipments(before.id).map(row => row.inventory_id)).toEqual([wh1.id]);

        fixture('stock-add', product.id, wh2.id, 4);

        // Shopper turns every 403 under /cpanel into a redirect to /cpanel/forbidden
        // (ShopperServiceProvider), JSON requests included: that redirect is the refusal.
        for (const [label, staffUser] of [['manager, role only', manager], ['manager with panel and order access but no orders.override_allocation', panelManager]] as const) {
            const context = await browser.newContext({ baseURL });
            contexts.push(context);
            const staff = await context.newPage();
            await staff.goto('/cpanel/login');
            await staff.getByRole('textbox', { name: /email/i }).fill(staffUser.email);
            await staff.locator('#form\\.password').fill(staffUser.password);
            await staff.getByRole('button', { name: /masuk|sign in|login/i }).click();
            await staff.waitForLoadState('networkidle');
            const detail = await staff.request.get(`/cpanel/orders/${before.id}/detail`, { maxRedirects: 0 });
            const denied = await override(staff, before.id, { moves: [move] });
            const deniedLogs = await staff.request.get('/cpanel/orders/allocation-logs', { maxRedirects: 0 });
            evidence(log, `${label} ${staffUser.email} (can override: ${staffUser.override}): GET order detail -> ${detail.status()} ${detail.headers().location ?? ''}; POST override -> ${denied.status()} ${denied.headers().location ?? ''}; GET /cpanel/orders/allocation-logs -> ${deniedLogs.status()} ${deniedLogs.headers().location ?? ''}`);
            await staff.goto(`/cpanel/orders/${before.id}/detail`);
            await staff.waitForLoadState('networkidle');
            const card = await staff.getByRole('button', { name: 'Pindahkan Stok Gudang' }).count();
            evidence(log, `  same user in the browser: lands on ${new URL(staff.url()).pathname}, override card buttons on screen: ${card}`);
            expect(card).toBe(0);
            expect(staffUser.override).toBe(false);
            expect(denied.status()).toBe(302);
            expect(denied.headers().location).toMatch(/\/cpanel\/forbidden$/);
            expect(deniedLogs.status()).toBe(302);
            expect(deniedLogs.headers().location).toMatch(/\/cpanel\/forbidden$/);
            expect(shipments(before.id).map(row => row.inventory_id)).toEqual([wh1.id]);
            expect(fixture('override-logs', before.id)).toHaveLength(0);
            expect(fixture('stock', product.id, wh2.id)).toBe(5);
        }

        const moved = await override(page, before.id, { moves: [move], reason: `HTTP override ${placed.number}` });
        const after = fixture('order', placed.number);
        const afterShipments = shipments(before.id);
        const variance = after.metadata?.allocation_shipping_variance;
        evidence(log, `admin POST move 2 WH1 -> WH2 -> ${moved.status()}; shipments ${JSON.stringify(afterShipments.map(row => [row.id, row.inventory_id, row.status, row.cost, row.service_code, row.lines.map(line => line.qty)]))}; stock WH1=${fixture('stock', product.id, wh1.id)} WH2=${fixture('stock', product.id, wh2.id)}; price_amount ${after.price_amount}; allocation_shipping_variance ${JSON.stringify(variance ?? null)}`);
        expect(moved.status()).toBe(204);
        expect(afterShipments.map(row => [row.inventory_id, row.lines[0].qty])).toEqual([[wh2.id, 2]]);
        expect(fixture('stock', product.id, wh1.id)).toBe(5);
        expect(fixture('stock', product.id, wh2.id)).toBe(3);
        // A pending invoice freezes the order total: the difference is recorded, not charged.
        expect(after.price_amount).toBe(before.price_amount);
        const oldTotal = shippingTotal(original);
        const newTotal = shippingTotal(afterShipments);

        if (newTotal === oldTotal) {
            expect(variance).toBeUndefined();
        } else {
            expect(variance).toMatchObject({ old_shipping_total: oldTotal, new_shipping_total: newTotal, variance: newTotal - oldTotal });
        }

        const httpLogs = fixture('override-logs', before.id);
        evidence(log, `audit rows after HTTP: ${JSON.stringify(httpLogs.map((row: { user_id: number; actor: { email: string }; from_inventory_id: number; to_inventory_id: number; payload: { reason?: string } }) => [row.actor?.email, row.from_inventory_id, row.to_inventory_id, row.payload.reason ?? null]))}`);
        expect(httpLogs).toHaveLength(1);
        expect(httpLogs[0].actor.email).toBe('admin@oceanmall.test');
        expect([httpLogs[0].from_inventory_id, httpLogs[0].to_inventory_id]).toEqual([wh1.id, wh2.id]);

        const reason = `UI override back ${placed.number}`;
        await page.goto(`/cpanel/orders/${before.id}/detail`);
        await expect(page.getByRole('button', { name: 'Pindahkan Stok Gudang' })).toBeVisible();
        await page.getByRole('spinbutton', { name: 'Jumlah (Qty)' }).fill('2');
        await page.getByRole('combobox', { name: 'Gudang Tujuan' }).click();
        await page.getByRole('option', { name: wh1.name, exact: true }).filter({ visible: true }).click();
        await page.getByLabel('Alasan Override (Opsional)').fill(reason);
        await settingsUpdate(page, () => page.getByRole('button', { name: 'Pindahkan Stok Gudang' }).click());
        const back = shipments(before.id);
        const uiLogs = fixture('override-logs', before.id);
        evidence(log, `admin card move 2 WH2 -> WH1 with reason: shipments ${JSON.stringify(back.map(row => [row.id, row.inventory_id, row.status, row.cost, row.lines.map(line => line.qty)]))}; stock WH1=${fixture('stock', product.id, wh1.id)} WH2=${fixture('stock', product.id, wh2.id)}; audit reason "${uiLogs.at(-1)?.payload.reason}" by ${uiLogs.at(-1)?.actor?.email}`);
        expect(back.map(row => [row.inventory_id, row.lines[0].qty])).toEqual([[wh1.id, 2]]);
        expect(fixture('stock', product.id, wh1.id)).toBe(3);
        expect(fixture('stock', product.id, wh2.id)).toBe(5);
        expect(uiLogs).toHaveLength(2);
        expect(uiLogs[1].payload.reason).toBe(reason);

        await page.goto('/cpanel/orders/allocation-logs');
        const logsPage = (await page.locator('main').innerText()).replace(/\s+/g, ' ');
        evidence(log, `/cpanel/orders/allocation-logs lists the order: ${logsPage.includes(placed.number)}, the UI reason: ${logsPage.includes(reason)}`);
        expect(logsPage).toContain(reason);

        const parcel = back[0].id;
        fixture('shipment-set', parcel, 'awb', `FV${Date.now()}`);
        const withAwb = await override(page, before.id, { moves: [move] });
        evidence(log, `shipment ${parcel} given an AWB, admin POST -> ${await refusal(withAwb)}`);
        expect(withAwb.status()).toBe(422);
        expect(await withAwb.text()).toContain('AWB');
        fixture('shipment-set', parcel, 'awb', 'null');

        fixture('shipment-set', parcel, 'status', 'label_created');
        const labelled = await override(page, before.id, { moves: [move] });
        evidence(log, `shipment ${parcel} status label_created, admin POST -> ${await refusal(labelled)}`);
        expect(labelled.status()).toBe(422);
        expect(await labelled.text()).toContain('before shipment labels are created');
        fixture('shipment-set', parcel, 'status', 'pending');
        expect(shipments(before.id).map(row => row.inventory_id)).toEqual([wh1.id]);
        expect(fixture('override-logs', before.id)).toHaveLength(2);

        const cancelled = await api.post(`/api/v1/orders/${placed.number}/cancel`, { data: { reason: 'L3-017 final verification done' } });
        evidence(log, `customer cancels ${placed.number} -> ${cancelled.status()}; stock WH1=${fixture('stock', product.id, wh1.id)} WH2=${fixture('stock', product.id, wh2.id)}`);
        expect(cancelled.status()).toBe(200);
        expect(fixture('stock', product.id, wh1.id)).toBe(5);
    } finally {
        await Promise.all(contexts.map(context => context.close()));
        await api.dispose();
        evidence(log, `delete managers: ${JSON.stringify([fixture('delete-user', manager.email), fixture('delete-user', panelManager.email)])}`);
    }
});
