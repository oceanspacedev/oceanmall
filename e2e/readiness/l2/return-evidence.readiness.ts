import { expect, test } from '@playwright/test';
import { loginAsCustomer } from '../../helpers/qa';

const receipt = {
    name: 'l2-transfer.png',
    mimeType: 'image/png',
    buffer: Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+ip1sAAAAASUVORK5CYII=', 'base64'),
};

test('L2-010 customer attaches evidence to a partial return', async ({ page }) => {
    const orderId = process.env.QA_L2_TRANSFER_ORDER ?? '52';
    await loginAsCustomer(page);
    await page.goto(`/account/orders/${orderId}`);
    await page.getByRole('button', { name: 'Ajukan retur' }).click();
    await page.getByPlaceholder('Alasan retur').fill('Kabel rusak');
    await page.getByPlaceholder('Jelaskan kondisi barang').fill('Satu dari dua kabel tidak berfungsi.');
    await page.getByText(/Maks 2/).locator('..').locator('input[type=number]').fill('1');
    await expect(page.getByLabel('Bukti retur (opsional)')).toBeVisible();
    await page.getByLabel('Bukti retur (opsional)').setInputFiles({ ...receipt, name: 'l2-return.png' });
    await page.getByRole('button', { name: 'Kirim pengajuan retur' }).click();
    await expect(page.getByText(/Kabel rusak \(requested\)/)).toBeVisible();
    const link = page.getByRole('link', { name: 'Bukti retur 1' });
    const response = await page.request.get(await link.getAttribute('href') ?? '');
    expect(response.headers()['content-type']).toBe('image/png');
    expect(await response.body()).toEqual(receipt.buffer);
});


test('L2-010 staff opens the evidence on order detail', async ({ page }) => {
    const orderId = process.env.QA_L2_TRANSFER_ORDER ?? '52';
    await page.goto('/cpanel/login');
    await page.waitForFunction(() => Reflect.has(window, 'Livewire'));
    await page.getByRole('textbox', { name: /email/i }).fill('admin@oceanmall.test');
    await page.locator('#form\\.password').fill('password123');
    await page.getByRole('button', { name: 'Masuk', exact: true }).click();
    await expect(page).toHaveURL(/\/cpanel\/dashboard/);
    await page.goto(`/cpanel/orders/${orderId}/detail`);

    const link = page.getByRole('link', { name: 'Bukti retur 1', exact: true });
    await expect(link).toBeVisible();
    const response = await page.request.get(await link.getAttribute('href') ?? '');
    expect(response.headers()['content-type']).toBe('image/png');
    expect(await response.body()).toEqual(receipt.buffer);
});
