import { expect, test } from '@playwright/test';

import { loginAsCustomer } from '../../helpers/qa';

test('L5A-001 keeps Rp 349.100 as whole rupiah through a manual order', async ({ page }) => {
    const itemPrice = /^Rp\s?349\.100$/;
    const totalPrice = /^Rp\s?364\.100$/;
    const productPath = '/shop/rapatech-power-ion-gan-45w-avs-charger';

    await loginAsCustomer(page);
    await page.goto('/cart');
    await expect(page.getByText(/keranjang masih kosong/i)).toBeVisible();

    await page.goto(productPath);
    await page.getByText('[AVS] Adaptor GaN45W Blue', { exact: true }).click();
    await expect(page.getByText(itemPrice).first()).toBeVisible();
    await page.getByRole('button', { name: 'Tambah ke keranjang' }).click();
    await expect(page.getByText('Produk ditambahkan ke keranjang.', { exact: true })).toBeVisible();

    await page.goto('/cart');
    await expect(page.getByText(itemPrice).first()).toBeVisible();
    await page.getByRole('link', { name: 'Bayar', exact: true }).click();
    await expect(page).toHaveURL(/\/checkout/);

    const submitAddress = page.getByRole('button', { name: 'Lanjut ke pengiriman' });

    if (await submitAddress.isVisible()) {
        await page.getByLabel('Nama depan', { exact: true }).fill('QA');
        await page.getByLabel('Nama belakang', { exact: true }).fill('IDR');
        await page.getByLabel('Alamat', { exact: true }).fill('Jl. Merdeka 1');
        await page.getByLabel('Nomor telepon', { exact: true }).fill('081234567890');
        await page.getByLabel('Provinsi', { exact: true }).fill('DKI Jakarta');
        await page.getByLabel('Kota', { exact: true }).fill('Jakarta');
        await page.getByLabel('Kode pos', { exact: true }).fill('10110');
        await submitAddress.click();
    }

    await page.locator('label').filter({ hasText: /Reguler/ }).click();
    await page.getByRole('button', { name: 'Lanjut ke pembayaran' }).click();
    await page.getByText('Bayar di tempat (COD)', { exact: true }).click();
    await expect(page.getByText(totalPrice).first()).toBeVisible();
    await page.getByRole('button', { name: 'Buat pesanan' }).click();
    await expect(page).toHaveURL(/\/checkout\/success\//);

    await page.getByRole('link', { name: 'Lihat pesanan' }).click();
    await expect(page).toHaveURL(/\/account\/orders\//);
    await expect(page.getByText('SKU: RAPA-POWER-ION-GAN-01', { exact: true })).toBeVisible();
    await expect(page.getByText(itemPrice).first()).toBeVisible();
    await expect(page.getByText(totalPrice).first()).toBeVisible();
});
