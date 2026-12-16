import { expect, test } from '@playwright/test';
import type { Locator } from '@playwright/test';
import {
    expectNoCriticalA11y,
    gotoFirstProduct,
    loginAsCustomer,
    selectFirstAvailableVariantIfNeeded,
} from './helpers/qa';

/**
 * Rate radios are visually hidden (`sr-only`) behind the courier card, so a
 * pointer click on the input is intercepted by the logo; click the card label
 * like a user would, falling back to a forced check.
 */
async function chooseRate(radio: Locator): Promise<void> {
    const label = radio.locator('xpath=ancestor::label[1]');

    if (await label.count()) {
        await label.first().click();

        return;
    }

    await radio.check({ force: true });
}

test.describe('TC-UI-CART — Cart & checkout (browser)', () => {
    test('TC-UI-CART-001 empty cart empty-state @smoke', async ({ page }) => {
        await page.goto('/cart');
        await expect(page.getByRole('main').getByRole('heading', { name: /keranjang/i })).toBeVisible();
        await expect(page.getByText(/keranjang masih kosong/i)).toBeVisible();
        await expect(page.getByRole('link', { name: /belanja sekarang/i })).toBeVisible();
        await expectNoCriticalA11y(page, 'cart-empty');
    });

    test('TC-UI-CART-002 add to cart from PDP @smoke', async ({ page }) => {
        await gotoFirstProduct(page);
        await selectFirstAvailableVariantIfNeeded(page);

        const addBtn = page.locator('main').getByRole('button', {
            name: /tambah ke keranjang/i,
        }).first();
        await expect(addBtn).toBeEnabled({ timeout: 15_000 });
        await Promise.all([
            page.waitForLoadState('networkidle').catch(() => undefined),
            addBtn.click(),
        ]);
        await page.waitForTimeout(400);

        await page.goto('/cart');
        await expect(page.getByText(/keranjang masih kosong/i)).toHaveCount(0);
        await expect(
            page.getByRole('link', { name: /bayar|checkout|lanjut|masuk untuk/i }).or(
                page.getByRole('button', { name: /bayar|checkout|lanjut|masuk untuk/i }),
            ).first(),
        ).toBeVisible({ timeout: 15_000 });
        await expectNoCriticalA11y(page, 'cart-with-items');
    });

    test('TC-UI-CHK-001 checkout address + rates happy path @smoke', async ({ page }) => {
        test.setTimeout(120_000);
        await loginAsCustomer(page);

        await gotoFirstProduct(page);
        await selectFirstAvailableVariantIfNeeded(page);
        const addBtn = page.locator('main').getByRole('button', {
            name: /tambah ke keranjang/i,
        }).first();
        await expect(addBtn).toBeEnabled({ timeout: 15_000 });
        await addBtn.click();
        await expect(page.getByText('Produk ditambahkan ke keranjang.', { exact: true })).toBeVisible();

        await page.goto('/checkout');
        await expect(page).toHaveURL(/\/checkout/);
        await expect(
            page.getByRole('heading', {
                name: /metode pengiriman|ringkasan pesanan|alamat pengiriman|lengkapi alamat/i,
            }).first(),
        ).toBeVisible();

        // Select a shipping rate when already past address (saved address session).
        const rate = page.locator('main').getByRole('radio').first();

        if (await rate.isVisible().catch(() => false)) {
            await chooseRate(rate);
            await expect(
                page.locator('main').getByText(/pengiriman|kurir|ongkir|pembayaran|qris|transfer|lanjut/i).filter({ visible: true }).first(),
            ).toBeVisible({ timeout: 15_000 });
            await expectNoCriticalA11y(page, 'checkout');

            return;
        }

        for (const [selector, value] of [
            ['#first_name', 'QA'],
            ['#last_name', 'Customer'],
            ['#street_address', 'Jl. Melawai Raya No. 1'],
            ['#phone_number', '081234567890'],
        ]) {
            const input = page.locator(selector);

            if (!(await input.inputValue()).trim()) {
                await input.fill(value);
            }
        }

        const dest = page.getByRole('searchbox', { name: /kecamatan pengiriman/i });

        if (await dest.isVisible().catch(() => false)) {
            await dest.fill('Jakarta Selatan');
            const suggestion = page.locator('main').getByRole('button').filter({
                hasText: /jakarta/i,
            }).first();
            await expect(suggestion).toBeVisible({ timeout: 20_000 });
            await suggestion.click();
        } else {
            const defaults: Array<[string, string]> = [
                ['#state', 'Jawa Barat'],
                ['#city', 'Cirebon'],
                ['#postal_code', '45153'],
            ];

            for (const [selector, value] of defaults) {
                const input = page.locator(selector);

                if (await input.isVisible().catch(() => false)) {
                    const current = await input.inputValue().catch(() => '');

                    if (!current.trim()) {
                        await input.fill(value);
                    }
                }
            }
        }

        await page.getByRole('button', { name: 'Lanjut ke pengiriman', exact: true }).click();

        await expect(
            page.getByText(/pengiriman|kurir|ongkir|pembayaran|qris|transfer|metode pengiriman/i).first(),
        ).toBeVisible({ timeout: 30_000 });

        // RajaOngkir quotes are fetched live and can take a while.
        const shippingRate = page.locator('main').getByRole('radio').first();
        await expect(shippingRate).toBeVisible({ timeout: 60_000 });
        await chooseRate(shippingRate);

        await expectNoCriticalA11y(page, 'checkout');
    });

    test('TC-UI-ACCT-001 account orders page', async ({ page }) => {
        await loginAsCustomer(page);
        await page.goto('/account/orders');
        await expect(page).toHaveURL(/\/account\/orders/);
        await expect(
            page.getByText(/Belum ada pesanan/i).or(page.getByText(/#ORD-/i)).or(
                page.getByRole('link', { name: /^Detail$/i }),
            ).first(),
        ).toBeVisible();
        await expectNoCriticalA11y(page, 'account-orders');
    });
});
