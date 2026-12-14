import { execFileSync } from 'node:child_process';

import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';

import { addApiCart, addWebCart, adminLogin, customerLogin, fixture, inertiaProps, openCheckout, settingsUpdate, warehousePin } from './support';

async function switchProvider(page: Page, path: string, provider: string, section: string): Promise<void> {
    await page.goto(`/cpanel/setting/${path}`);
    await page.getByRole('button', { name: 'Ganti Penyedia Aktif' }).click();
    const modal = page.locator('.fi-modal-window').filter({ visible: true }).last();
    await modal.locator('select[id$=".provider"]').selectOption(provider);
    await settingsUpdate(page, () => modal.getByRole('button', { name: /kirim|simpan|submit/i }).last().click());
    await expect.poll(() => fixture('setting', `active_${section}_provider`)).toEqual({ [`active_${section}_provider`]: provider });
    const status = execFileSync('php', ['artisan', 'providers:status'], { encoding: 'utf8' });
    console.log(status.split('\n').find(line => line.includes(`| ${section} `)));
    expect(status).toMatch(new RegExp(`\\| ${section}\\s+\\| ${provider}\\s+\\|`));
}

test('L3-023 General settings persist a cleaned invoice prefix and print PKP data', async ({ page }) => {
    const keys = ['name', 'legal_name', 'default_currency_id', 'is_pkp', 'company_npwp', 'pkp_name', 'pkp_address', 'invoice_prefix'];
    const original = fixture('settings-backup', ...keys);
    const order = fixture('invoice-fixture');
    await adminLogin(page);

    try {
        await page.goto('/cpanel/setting/general');
        const form = page.locator('form[wire\\:submit="store"]');
        await form.getByLabel('Nama toko').fill('L3 Readiness Store');
        await form.getByLabel('Nama hukum perusahaan').fill('L3 Readiness Legal');
        const pkp = form.locator('button[id$=".is_pkp"]');

        if (await pkp.getAttribute('aria-checked') === 'false') {
            await pkp.click();
        }

        await form.getByLabel('NPWP Perusahaan / PKP').fill('01.234.567.8-901.000');
        await form.getByLabel('Nama Badan Usaha PKP').fill('L3 Readiness PKP');
        await form.getByLabel('Alamat Terdaftar Faktur Pajak').fill('Jl. Readiness No. 3');
        await form.getByLabel('Prefiks Nomor Invoice').fill('qa*L3');
        await form.getByRole('combobox', { name: 'Mata uang default' }).click();
        await page.getByRole('option', { name: 'Indonesia, Rupiah', exact: true }).click();
        await settingsUpdate(page, () => form.getByRole('button', { name: /simpan|save/i }).click());

        const settings = fixture('setting', ...keys);
        console.log('L3-023 saved prefix', settings.invoice_prefix);
        await page.reload();
        const renderedPrefix = await page.getByLabel('Prefiks Nomor Invoice').inputValue();
        await page.goto(`/cpanel/orders/${order.id}/invoice`);
        await expect(page.locator('body')).toContainText('L3 Readiness PKP');
        await expect(page.locator('body')).toContainText('01.234.567.8-901.000');
        await expect(page.locator('body')).toContainText('Jl. Readiness No. 3');
        await expect(page.locator('body')).toContainText('PPN 11%');
        await expect(page.locator('body')).toContainText(/QAL3-\d{6}-\d{5}/);
        expect(settings).toMatchObject({ name: 'L3 Readiness Store', invoice_prefix: 'QAL3' });
        expect(renderedPrefix).toBe('QAL3');
    } finally {
        fixture('settings-restore', JSON.stringify(original));
    }
});

test('L3-024 operator shipping switch changes checkout and providers:status', async ({ page, playwright, baseURL }) => {
    const product = fixture('product');
    const customer = fixture('customer');
    const original = fixture('settings-backup', 'active_shipping_provider');
    await adminLogin(page);
    await warehousePin(page);
    const api = await playwright.request.newContext({ baseURL, extraHTTPHeaders: { Authorization: `Bearer ${customer.token}`, Accept: 'application/json' } });

    try {
        await addApiCart(api, product.id);
        await switchProvider(page, 'carriers', 'none', 'shipping');
        const manual = await openCheckout(api);
        expect(manual.shipping_rates).toHaveLength(1);
        expect(manual.shipping_rates[0]).toMatchObject({ amount: 15000 });

        await switchProvider(page, 'carriers', 'komerce', 'shipping');
        const provider = await openCheckout(api);
        expect(provider.shipping_rates.length).toBeGreaterThan(0);
        expect(provider.shipping_rates.every((row: { provider: string }) => row.provider === 'shipping_delivery')).toBe(true);
    } finally {
        fixture('settings-restore', JSON.stringify(original));
        await api.dispose();
    }
});

async function setTaxMode(page: Page, taxZone: number, inclusive: boolean) {
    await page.goto(`/cpanel/setting/taxes?tax-zone=${taxZone}`);
    const zoneHeader = page.getByRole('heading', { name: 'Indonesia', exact: true }).locator('xpath=ancestor::div[contains(@class,"justify-between")][1]');
    await zoneHeader.getByRole('button').first().click();
    const toggle = page.getByRole('switch', { name: 'Termasuk pajak' });
    await expect(toggle).toBeVisible();

    if (await toggle.getAttribute('aria-checked') !== String(inclusive)) {
        await toggle.click();
    }

    await settingsUpdate(page, () => page.getByRole('button', { name: /simpan|save/i }).filter({ visible: true }).last().click());
    await expect.poll(() => fixture('tax-zone').is_tax_inclusive).toBe(inclusive);
}

test('L3-027 PPN cart and checkout totals follow the tax setting', async ({ page, browser, baseURL }) => {
    const zone = fixture('tax-zone');
    const product = fixture('product', 111000);
    const customer = fixture('customer');
    const context = await browser.newContext({ baseURL });
    const storefront = await context.newPage();
    await adminLogin(page);
    await warehousePin(page);

    try {
        await customerLogin(storefront, customer.email);
        await addWebCart(storefront, product);
        const checkout = await inertiaProps(storefront, '/checkout');
        expect(checkout.cartContext.total).toBe(111000);
        await setTaxMode(page, zone.id, false);
        const response = await inertiaProps(storefront, '/cart');
        await storefront.reload();
        console.log('L3-027 exclusive before address', JSON.stringify({
            label: response.shop.tax_label, cart: response.cartContext,
        }));
        expect(response.shop.tax_label).toBe('belum pajak');
        expect(response.cartContext.total).toBe(123210);
        await expect(storefront.locator('main')).toContainText('123.210');
    } finally {
        await setTaxMode(page, zone.id, zone.is_tax_inclusive);
        await context.close();
    }
});
