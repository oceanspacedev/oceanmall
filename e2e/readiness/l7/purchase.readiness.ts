import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
import { selectFirstAvailableVariantIfNeeded } from '../../helpers/qa';

const productA = '/shop/minimo-kabel-data-4-in-1-240w-spiral-fragrance-edition';
const productB = '/shop/minimo-kabel-data-4-in-1-series-spiral-lanyard-rgb-light';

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
    console.log('cart add:', product, added.status());
}

async function quote(page: Page, address: string) {
    await page.goto('/checkout');
    const savedAddress = page.getByText(address, { exact: false }).first();
    await expect(savedAddress).toBeVisible();
    await savedAddress.click();
    await expect(page.getByRole('heading', { name: 'Metode pengiriman' })).toBeVisible({ timeout: 45_000 });
    const rate = page.locator('main label:has(input[type="radio"])').first();
    await expect(rate).toBeVisible({ timeout: 45_000 });
    const rateText = await rate.innerText();
    await rate.click();
    console.log('checkout address and rate:', address, rateText.replace(/\s+/g, ' '));
}

test('L7-006 and L7-007 two storefront sessions quote independently and one places a sandbox order', async ({ browser, baseURL }) => {
    test.setTimeout(150_000);
    const contextA = await browser.newContext({ baseURL });
    const contextB = await browser.newContext({ baseURL });
    const a = await contextA.newPage();
    const b = await contextB.newPage();

    await signIn(a, 'customer-a-l7@oceanmall.test');
    await signIn(b, 'customer-b-l7@oceanmall.test');
    await addItem(a, productA);
    await addItem(b, productB);

    await Promise.all([a.goto('/cart'), b.goto('/cart')]);
    for (const [page, own, other] of [[a, productA, productB], [b, productB, productA]] as const) {
        await expect(page.locator(`main a[href$="${own}"]`).first()).toBeVisible();
        await expect(page.locator(`main a[href$="${other}"]`)).toHaveCount(0);
    }
    console.log('concurrent cart requests: each customer sees only their own item');

    await quote(a, 'Jl. Melawai QA A');
    await expect(a.getByText('Jl. Gambir QA B', { exact: false })).toHaveCount(0);
    await quote(b, 'Jl. Gambir QA B');
    await expect(b.getByText('Jl. Melawai QA A', { exact: false })).toHaveCount(0);
    await a.getByRole('button', { name: /lanjut ke pembayaran/i }).click();
    const va = a.locator('main label').filter({ hasText: /bca/i }).first();
    await expect(va).toBeVisible({ timeout: 30_000 });
    await va.click();
    await a.getByRole('button', { name: /bayar sekarang/i }).click();
    await expect(a).toHaveURL(/\/checkout\/success\/\d+/, { timeout: 45_000 });
    console.log('placed order:', new URL(a.url()).pathname);
});
