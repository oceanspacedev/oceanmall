import { writeFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';
import {
    gotoFirstProduct,
    selectFirstAvailableVariantIfNeeded,
} from '../../helpers/qa';

const here = dirname(fileURLToPath(import.meta.url));
const evidence = resolve(
    here,
    '../../../docs/production-readiness/lanes/l4/evidence/web',
);

function env(name: string): string {
    const value = process.env[name];

    if (!value) {
        throw new Error(`${name} is required for this L4 step`);
    }

    return value;
}

test('L4-017 helper adds a Web cart line for the app agreement check', async ({
    page,
}) => {
    await page.goto('/login');
    await page.getByLabel('Email').fill(env('L4_EMAIL'));
    await page.locator('#password').fill(env('L4_PASSWORD'));
    await page.getByRole('button', { name: /masuk/i }).click();
    await expect(page).not.toHaveURL(/\/login$/, { timeout: 20_000 });

    await gotoFirstProduct(page);
    await selectFirstAvailableVariantIfNeeded(page);
    const productName = (
        (await page
            .locator('main h1')
            .filter({ hasNotText: 'Detail produk' })
            .first()
            .textContent()) ?? ''
    ).trim();
    const addButton = page
        .locator('main')
        .getByRole('button', { name: /tambah ke keranjang/i })
        .first();
    await expect(addButton).toBeEnabled({ timeout: 15_000 });
    await addButton.click();

    await page.goto('/cart');

    if (productName !== '') {
        await expect(page.getByText(productName).first()).toBeVisible({
            timeout: 20_000,
        });
    }

    await page.screenshot({
        path: `${evidence}/l4-017-web-added-line.png`,
        fullPage: true,
    });
    writeFileSync(`${evidence}/l4-017-web-added-line.txt`, `${productName}\n`);
});
