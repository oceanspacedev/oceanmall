import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
import { selectFirstAvailableVariantIfNeeded } from '../../helpers/qa';

// Two customers on one Octane worker (start Octane with --workers=1): every
// request of one alternates with a request of the other, so state kept on the
// worker between requests would show up in the other customer's page.
const customerA = {
    email: 'customer-a-l7@oceanmall.test',
    product: '/shop/minimo-kabel-data-4-in-1-240w-spiral-fragrance-edition',
    street: 'Jl. Melawai QA A',
};
const customerB = {
    email: 'customer-b-l7@oceanmall.test',
    product: '/shop/minimo-kabel-data-4-in-1-series-spiral-lanyard-rgb-light',
    street: 'Jl. Gambir QA B',
};

async function signIn(page: Page, email: string) {
    await page.goto('/login');
    await page.getByLabel('Email').fill(email);
    await page.locator('#password').fill('password123');
    await page.getByRole('button', { name: /^masuk$/i }).click();
    await expect(page).not.toHaveURL(/\/login$/);
}

async function addItem(page: Page, product: string) {
    await page.goto(product);
    await selectFirstAvailableVariantIfNeeded(page);
    const button = page.locator('main').getByRole('button', { name: /tambah ke keranjang/i }).first();
    const [added] = await Promise.all([
        page.waitForResponse((response) => new URL(response.url()).pathname === '/cart'
            && response.request().method() === 'POST'),
        button.click(),
    ]);
    expect(added.status()).toBeLessThan(400);
}

async function pickAddress(page: Page, own: string, other: string) {
    await page.goto('/checkout?step=1');
    await expect(page.getByText('Alamat tersimpan')).toBeVisible();
    await expect(page.getByText(other, { exact: false })).toHaveCount(0);
    await page.getByText(own, { exact: false }).first().click();
    await expect(page.getByRole('heading', { name: 'Metode pengiriman' })).toBeVisible({ timeout: 45_000 });
}

// The sandbox fails JNE pickups and books J&T EZ (LANE-GUIDE "Known sandbox behaviour").
async function pickRate(page: Page, carrier: RegExp = /./): Promise<string> {
    const rate = page.locator('main label:has(input[type="radio"])').filter({ hasText: carrier }).first();
    await expect(rate).toBeVisible({ timeout: 45_000 });
    const text = (await rate.innerText()).replace(/\s+/g, ' ');
    await rate.click();

    return text;
}

test('L7-006 and L7-007 two customers on one worker keep their own cart and quote, one pays by VA', async ({ browser, baseURL }) => {
    test.setTimeout(180_000);
    const a = await (await browser.newContext({ baseURL })).newPage();
    const b = await (await browser.newContext({ baseURL })).newPage();

    await signIn(a, customerA.email);
    await signIn(b, customerB.email);
    await addItem(a, customerA.product);
    await addItem(b, customerB.product);

    for (const [page, own, other] of [[a, customerA, customerB], [b, customerB, customerA]] as const) {
        await page.goto('/cart');
        await expect(page.locator(`main a[href$="${own.product}"]`).first()).toBeVisible();
        await expect(page.locator(`main a[href$="${other.product}"]`)).toHaveCount(0);
    }

    console.log('cart: each customer sees only their own item');

    await pickAddress(a, customerA.street, customerB.street);
    await pickAddress(b, customerB.street, customerA.street);
    console.log('rate A:', await pickRate(a));
    console.log('rate B:', await pickRate(b));

    // A's checkout still holds A's address after B quoted on the same worker.
    await a.goto('/checkout?step=1');
    await expect(a.locator('#street_address')).toHaveValue(customerA.street);
    await a.goto('/checkout?step=2');
    console.log('rate A again:', await pickRate(a, /J&T/));
    await a.getByRole('button', { name: /lanjut ke pembayaran/i }).click();

    const va = a.locator('main label').filter({ hasText: /bca/i }).first();
    await expect(va).toBeVisible({ timeout: 30_000 });
    await va.click();
    await a.getByRole('button', { name: /bayar sekarang/i }).click();
    await expect(a).toHaveURL(/\/checkout\/success\/\d+/, { timeout: 60_000 });
    const orderId = new URL(a.url()).pathname.split('/').pop();
    console.log('placed order:', orderId);

    // The order is A's: A's account shows it, B's is refused.
    const own = await a.goto(`/account/orders/${orderId}`);
    expect(own?.status()).toBe(200);
    const foreign = await b.goto(`/account/orders/${orderId}`);
    expect([403, 404]).toContain(foreign?.status());
    console.log('account order page: A', own?.status(), '| B', foreign?.status());

    // B's cart is untouched by A's order.
    await b.goto('/cart');
    await expect(b.locator(`main a[href$="${customerB.product}"]`).first()).toBeVisible();
    console.log('cart B after A ordered: still holds B item');
});
