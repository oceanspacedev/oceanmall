import { expect, test } from '@playwright/test';
import type { Locator } from '@playwright/test';
import {
    expectNoCriticalA11y,
    gotoFirstProduct,
    loginAsCustomer,
    selectFirstAvailableVariantIfNeeded,
} from './helpers/qa';

/**
 * Select the real shipping card, not a generic radio elsewhere in the
 * responsive layout. Exercise touch on mobile and pointer on desktop.
 */
async function chooseRate(radio: Locator, mobile: boolean): Promise<void> {
    const label = radio.locator('xpath=ancestor::label[1]');
    await expect(label).toBeVisible();

    if (mobile) {
        await label.tap();
    } else {
        await label.click();
    }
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

    test('TC-UI-CHK-001 checkout address + rates happy path @smoke', async ({ page }, testInfo) => {
        test.setTimeout(180_000);
        await loginAsCustomer(page);

        // Both browser projects and retries use the same seeded QA account.
        // Empty the old cart via the normal UI rather than reusing its checkout.
        await page.goto('/cart');
        const main = page.getByRole('main');
        const clear = page.getByRole('button', { name: 'Kosongkan', exact: true })
            .filter({ visible: true });

        if (await clear.count()) {
            page.once('dialog', (dialog) => dialog.accept());
            await clear.first().click();
        }

        await expect(main.getByText(/keranjang masih kosong/i)).toBeVisible();

        await gotoFirstProduct(page);
        await selectFirstAvailableVariantIfNeeded(page);
        const addBtn = main.getByRole('button', { name: /tambah ke keranjang/i }).first();
        await expect(addBtn).toBeEnabled({ timeout: 15_000 });
        await addBtn.click();
        await expect(page.getByText('Produk ditambahkan ke keranjang.', { exact: true })).toBeVisible();

        // Request step one explicitly; /checkout alone resumes a prior step.
        await page.goto('/checkout?step=1');
        await expect(main.getByRole('heading', { name: 'Alamat pengiriman', exact: true })).toBeVisible();

        for (const [selector, value] of [
            ['#first_name', 'QA'],
            ['#last_name', 'Customer'],
            ['#street_address', 'Jl. Merdeka No. 1'],
            ['#phone_number', '081234567890'],
        ]) {
            await main.locator(selector).fill(value);
        }

        const dest = main.getByRole('searchbox', { name: /kecamatan pengiriman/i });

        if (await dest.isVisible()) {
            const change = main.getByRole('button', { name: 'Ganti', exact: true });

            if (await change.isVisible()) {
await change.click();
}

            // Known synthetic test route from Cirebon to Gambir.
            await dest.fill('Gambir');
            const suggestion = main.getByRole('button', { name: /GAMBIR.*JAKARTA PUSAT/i }).first();
            await expect(suggestion).toBeVisible({ timeout: 30_000 });
            await suggestion.click();
            await expect(dest).toHaveValue(/GAMBIR/i);
        }

        for (const [selector, value] of [
            ['#state', 'DKI Jakarta'], ['#city', 'Jakarta Pusat'], ['#postal_code', '10110'],
        ]) {
            const input = main.locator(selector);

            if (await input.isEditable() && !(await input.inputValue()).trim()) {
await input.fill(value);
}
        }

        // Synthetic destination pin: avoid depending on IP geolocation or
        // geocoding availability during a local QA run.
        const location = main.getByRole('button', { name: /gunakan lokasi saya|perbarui lokasi/i });

        if (await location.isVisible()) {
            await page.context().grantPermissions(['geolocation']);
            await page.context().setGeolocation({ latitude: -6.1754, longitude: 106.8272 });
            await location.click();
            await expect(main.getByText(/-6\.175400,106\.827200/)).toBeVisible();
        }

        await main.getByRole('button', { name: 'Lanjut ke pengiriman', exact: true }).click();
        // This fixture orders one product from one inventory. Target the
        // named single-shipment shipping input, not any responsive UI radio.
        const rate = main.locator('input[type="radio"][name="checkout_shipping_service"]').first();
        await expect(rate, 'Checkout must return a purchasable delivery rate').toBeAttached({ timeout: 90_000 });
        await expect(rate).not.toHaveValue('');
        const next = main.getByRole('button', { name: 'Lanjut ke pembayaran', exact: true });
        await chooseRate(rate, testInfo.project.name === 'mobile-chrome');
        await expect(rate).toBeChecked();
        // Diagnose a DOM/state mismatch without forcing selection or exposing
        // any checkout addresses, credentials, or customer data.

        try {
            await expect(next).toBeEnabled();
        } catch (error) {
            console.log('QA shipping selection:', JSON.stringify(await rate.evaluate((element) => {
                const input = element as HTMLInputElement;
                const label = input.closest('label');

                return {
                    name: input.name,
                    checked: input.checked,
                    hasServiceCode: input.value.trim() !== '',
                    cardSelected: label?.classList.contains('border-primary'),
                    matchingRadios: document.querySelectorAll('input[name="checkout_shipping_service"]').length,
                };
            })));

            throw error;
        }

        await next.click();
        await expect(main.getByRole('heading', { name: 'Metode pembayaran', exact: true })).toBeVisible({ timeout: 30_000 });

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
