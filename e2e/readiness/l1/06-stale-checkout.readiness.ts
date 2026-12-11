import { expect, test } from '@playwright/test';
import {
    addToCart,
    chooseRate,
    customerPassword,
    loginCustomer,
    payWith,
    probe,
    readState,
    rupiah,
    saveEvidence,
    screenshot,
} from './helpers';

/**
 * Checkout state that went stale after the courier was quoted: the cart changed in another
 * tab (L1-029), the address changed (L1-030). And the cart a customer finds when signing in:
 * the cart they left and a guest cart merged into it (L1-031).
 */
test.describe.configure({ mode: 'serial' });

const CHARGER = 'oraimo-cannon-charger-18w-pd-2-0-ocw-e5184';
const TRIMMER = 'oraimo-smart-trimmer-5w-opc-cl30';

test('L1-029 the cart changes in another tab after the courier was picked: no order at the old quote', async ({ page }) => {
    test.setTimeout(240_000);
    await loginCustomer(page, readState().recoveryCustomer, customerPassword);
    await addToCart(page, CHARGER);
    await page.goto('/checkout');
    await chooseRate(page, 'J&T Express - EZ');
    const quoted = (await page.locator('main').innerText()).replace(/ /g, ' ');

    // Another tab adds a second, heavier item while this one shows the payment step.
    const other = await page.context().newPage();
    await addToCart(other, TRIMMER);
    await other.close();

    const ordersBefore = await page.request.get('/account/orders').then((r) => r.text());
    await page.getByText('BCA Virtual Account', { exact: true }).first().click();
    const placed = page.waitForResponse((r) => r.url().includes('/checkout/place-order'));
    await page.getByRole('button', { name: /bayar sekarang/i }).click();
    const placeStatus = (await placed).status();
    await expect(page.getByRole('button', { name: /memproses/i })).toHaveCount(0, { timeout: 60_000 });
    await page.waitForLoadState('networkidle');
    await screenshot(page, 'L1-029-stale-cart-refused');
    const after = (await page.locator('main').innerText()).replace(/ /g, ' ');
    const ordersAfter = await page.request.get('/account/orders').then((r) => r.text());

    saveEvidence('L1-029-cart-changed.txt', ['--- payment step before the other tab ---', quoted, `--- after paying from the stale page (place-order HTTP ${placeStatus}) ---`, page.url(), after].join('\n'));
    expect(page.url()).not.toMatch(/checkout\/success/);
    expect((ordersAfter.match(/ORD-\d{8}-\d{6}/g) ?? []).length).toBe((ordersBefore.match(/ORD-\d{8}-\d{6}/g) ?? []).length);

    // The checkout asks for the courier again and quotes both items.
    await page.goto('/checkout');
    await expect(page.getByRole('heading', { name: /metode pengiriman/i })).toBeVisible({ timeout: 60_000 });
});

test('L1-030 the address changes after the courier was picked: the courier is picked again for the new address', async ({ page }) => {
    test.setTimeout(240_000);
    await loginCustomer(page, readState().recoveryCustomer, customerPassword);
    await page.goto('/checkout');
    await chooseRate(page, 'J&T Express - EZ');
    const firstShipping = rupiah(await page.locator('main dt', { hasText: 'Ongkir' }).locator('xpath=following-sibling::dd[1]').innerText());

    await page.getByRole('button', { name: /alamat/i }).first().click();
    await page.getByLabel('Nama depan').fill('Pembeli');
    await page.getByLabel('Nama belakang').fill('Alamat Baru');
    await page.getByLabel('Alamat', { exact: true }).fill('Jl. Melawai Raya No. 5');
    await page.getByLabel('Nomor telepon').fill('081234567891');
    // Same search as before: answered from the 30-day destination cache.
    await page.getByRole('button', { name: 'Ganti' }).click();
    await page.getByRole('searchbox', { name: /kecamatan pengiriman/i }).fill('Kebayoran Baru');
    await page.getByRole('button', { name: /^MELAWAI, KEBAYORAN BARU/ }).first().click();
    await page.getByRole('button', { name: /lanjut ke pengiriman/i }).click();
    await expect(page.getByRole('heading', { name: /metode pengiriman/i })).toBeVisible({ timeout: 60_000 });
    await expect(page.locator('main dt', { hasText: 'Ongkir' }).locator('xpath=following-sibling::dd[1]')).toHaveText(/Dihitung/);
    await screenshot(page, 'L1-030-courier-asked-again');

    await chooseRate(page, 'J&T Express - EZ');
    const number = await payWith(page, 'BCA Virtual Account');
    const order = probe(number);
    const address = (order.order.metadata as { shipping_address?: Record<string, string> }).shipping_address ?? {};

    saveEvidence('L1-030-address-changed.txt', JSON.stringify({ firstShipping, order: order.order, shipments: order.shipments.map((s) => ({ cost: s.cost, service: s.service_code })), money: order.money_check }, null, 2));
    expect(address.street_address).toBe('Jl. Melawai Raya No. 5');
    expect(String(address.destination_label)).toMatch(/^MELAWAI/);
    expect(order.money_check.matches).toBe(true);
});

test('L1-031 signing in brings back the cart the customer left and merges the guest cart', async ({ browser }) => {
    test.setTimeout(240_000);
    const email = readState().recoveryCustomer;

    // Device A: the customer leaves an item in the cart and signs out.
    const deviceA = await browser.newContext();
    const a = await deviceA.newPage();
    await loginCustomer(a, email, customerPassword);
    await a.goto('/cart');
    const clear = a.getByRole('button', { name: 'Kosongkan' });

    if (await clear.isVisible().catch(() => false)) {
        // The cart asks with window.confirm.
        a.once('dialog', (dialog) => void dialog.accept());
        await clear.click();
        await expect(a.getByText(/keranjang masih kosong/i)).toBeVisible();
    }

    await addToCart(a, CHARGER);
    await a.getByRole('link', { name: 'Akun' }).click();
    await a.getByRole('button', { name: 'Keluar' }).first().click();
    await expect(a).not.toHaveURL(/\/dashboard|\/account/, { timeout: 20_000 });
    await deviceA.close();

    // Device B, fresh session: signing in shows the cart left on device A.
    const deviceB = await browser.newContext();
    const b = await deviceB.newPage();
    await loginCustomer(b, email, customerPassword);
    await b.goto('/cart');
    await expect(b.locator('main')).toContainText('Oraimo Cannon Charger');
    await screenshot(b, 'L1-031-cart-restored');
    await b.getByRole('link', { name: 'Akun' }).click();
    await b.getByRole('button', { name: 'Keluar' }).first().click();
    await expect(b).not.toHaveURL(/\/dashboard|\/account/, { timeout: 20_000 });
    await b.goto('/login');
    await expect(b.locator('#email')).toBeVisible();

    // Still on device B, as a guest: add another product, then sign in again.
    await addToCart(b, TRIMMER);
    await loginCustomer(b, email, customerPassword);
    await b.goto('/cart');
    const cart = await b.locator('main').innerText();
    await screenshot(b, 'L1-031-guest-cart-merged');
    saveEvidence('L1-031-carts-at-sign-in.txt', cart);
    expect(cart).toContain('Keranjang (2)');
    expect(cart).toContain('Oraimo Cannon Charger');
    expect(cart).toContain('Oraimo Smart Trimmer');
    await deviceB.close();
});
