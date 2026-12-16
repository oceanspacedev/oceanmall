import { execFileSync } from 'node:child_process';

import { expect, test } from '@playwright/test';
import type { APIRequestContext, Page } from '@playwright/test';

import { addApiCart, addWebCart, adminLogin, apiData, customerLogin, inertiaProps, openCheckout, settingsUpdate } from '../l3/support';
import { evidence, fixture, root } from './support';

/**
 * L3-025 (carrier switch and a manual zone option) and L3-026 (payment method switch and the
 * active payment provider), driven in /cpanel and read back from API checkout, web checkout and
 * the storefront footer. Quotes come from the Komerce Delivery sandbox. Every switch, the
 * provider settings and the zone option are put back as they were found.
 */

type Rate = { provider?: string; carrier_code?: string; service_code: string; name?: string; amount: number };
type Method = { id: number; slug?: string; driver: string; title?: string; name?: string };

function api(playwright: { request: { newContext: (options: object) => Promise<APIRequestContext> } }, baseURL: string | undefined, token: string) {
    return playwright.request.newContext({ baseURL, extraHTTPHeaders: { Authorization: `Bearer ${token}`, Accept: 'application/json' } });
}

async function footer(page: Page): Promise<{ couriers: string[]; payments: string[] }> {
    const props = await inertiaProps(page, '/');

    return { couriers: props.shop.shipping_couriers.map((row: { code: string }) => row.code), payments: props.shop.payment_methods.map((row: { key: string }) => row.key) };
}

function providerLine(section: 'payment' | 'shipping'): string {
    const status = execFileSync('php', ['artisan', 'providers:status'], { cwd: root, encoding: 'utf8' });

    return (status.split('\n').find(line => line.includes(`| ${section} `)) ?? '').replace(/\s+/g, ' ').trim();
}

async function switchProvider(page: Page, path: 'carriers' | 'payment-methods', provider: string, section: 'payment' | 'shipping'): Promise<void> {
    await page.goto(`/cpanel/setting/${path}`);
    await page.getByRole('button', { name: 'Ganti Penyedia Aktif' }).click();
    const modal = page.locator('.fi-modal-window').filter({ visible: true }).last();
    await modal.locator('select[id$=".provider"]').selectOption(provider);
    await settingsUpdate(page, () => modal.getByRole('button', { name: /kirim|simpan|submit/i }).last().click());
    await expect.poll(() => fixture('setting', `active_${section}_provider`)).toEqual({ [`active_${section}_provider`]: provider });
}

async function toggleRow(page: Page, path: string, name: string, driver: string, on: boolean, current: () => boolean): Promise<void> {
    await page.goto(`/cpanel/setting/${path}`);
    await page.getByRole('searchbox', { name: 'Cari' }).fill(name);
    const row = page.getByRole('row').filter({ has: page.getByRole('cell', { name, exact: true }) }).filter({ has: page.getByRole('cell', { name: driver, exact: true }) });
    await expect(row).toHaveCount(1);
    const status = row.getByRole('switch', { name: 'Status' });
    await expect(status).toBeVisible();

    if ((await status.getAttribute('aria-checked')) !== String(on)) {
        await settingsUpdate(page, () => status.click());
    }

    await expect.poll(current).toBe(on);
}

test('L3-025 a carrier switched off leaves quotes and footer, and a manual zone option sells in manual mode', async ({ page, playwright, baseURL }) => {
    test.setTimeout(300_000);
    const log = 'l3-025-carriers-zones.txt';
    evidence(log, `# L3-025 run ${new Date().toISOString()}`);
    const settings = fixture('settings-backup', 'active_shipping_provider');
    evidence(log, `active_shipping_provider before: ${JSON.stringify(settings)}; ${providerLine('shipping')}`);
    const customer = fixture('customer');
    const product = fixture('product', 140000, 10);
    const client = await api(playwright, baseURL, customer.token);
    const option = `FV Kurir Toko ${Date.now()}`;
    let carrier: { slug: string; name: string; is_enabled: boolean } | null = null;
    await adminLogin(page);

    try {
        await addApiCart(client, product.id);
        const first = (await openCheckout(client)).shipping_rates as Rate[];
        const codes = [...new Set(first.map(rate => String(rate.carrier_code ?? '').toLowerCase()))];
        evidence(log, `quote 1 carriers: ${JSON.stringify(codes)} (${first.length} rates); footer: ${JSON.stringify((await footer(page)).couriers)}`);
        const code = codes.find(candidate => candidate !== 'jnt' && candidate !== '' && fixture('carrier', candidate)?.is_enabled) ?? codes[0];
        carrier = fixture('carrier', code);
        expect(carrier?.is_enabled).toBe(true);
        expect((await footer(page)).couriers).toContain(code);

        await toggleRow(page, 'carriers', carrier!.name, 'RajaOngkir', false, () => fixture('carrier', code).is_enabled);
        const off = (await openCheckout(client)).shipping_rates as Rate[];
        const footerOff = (await footer(page)).couriers;
        evidence(log, `${carrier!.name} switched off in /cpanel/setting/carriers: quote carriers ${JSON.stringify([...new Set(off.map(rate => String(rate.carrier_code ?? '').toLowerCase()))])}; footer ${JSON.stringify(footerOff)}`);
        expect(off.length).toBeGreaterThan(0);
        expect(off.some(rate => String(rate.carrier_code ?? '').toLowerCase() === code)).toBe(false);
        expect(footerOff).not.toContain(code);

        await toggleRow(page, 'carriers', carrier!.name, 'RajaOngkir', true, () => fixture('carrier', code).is_enabled);
        const on = (await openCheckout(client)).shipping_rates as Rate[];
        const footerOn = (await footer(page)).couriers;
        evidence(log, `${carrier!.name} switched on again: quote carriers ${JSON.stringify([...new Set(on.map(rate => String(rate.carrier_code ?? '').toLowerCase()))])}; footer ${JSON.stringify(footerOn)}`);
        expect(on.some(rate => String(rate.carrier_code ?? '').toLowerCase() === code)).toBe(true);
        expect(footerOn).toContain(code);

        await page.goto('/cpanel/setting/zones?zone=1');
        await page.getByRole('button', { name: 'Tambah Opsi' }).click();
        await page.locator('#form\\.name').fill(option);
        await page.locator('#form\\.price').fill('12345');
        await page.getByRole('combobox', { name: 'Kurir' }).click();
        await page.getByRole('option', { name: 'Kurir Toko / Pengiriman Lokal', exact: true }).click();
        await page.locator('#form\\.description').fill('Opsi uji akhir L3-025');
        const visible = page.locator('#form\\.is_enabled');

        if ((await visible.getAttribute('aria-checked')) !== 'true') {
            await visible.click();
        }

        await settingsUpdate(page, () => page.getByRole('button', { name: 'Simpan', exact: true }).filter({ visible: true }).last().click());
        const saved = (fixture('carrier-options') as { name: string; price: number; is_enabled: boolean }[]).find(row => row.name === option);
        evidence(log, `zone option added in /cpanel/setting/zones: ${JSON.stringify(saved)}`);
        expect(saved).toMatchObject({ price: 12345, is_enabled: true });
        await expect(page.getByText(option, { exact: true })).toBeVisible();

        await switchProvider(page, 'carriers', 'none', 'shipping');
        evidence(log, `shipping provider switched to none: ${providerLine('shipping')}`);
        const manual = (await openCheckout(client)).shipping_rates as Rate[];
        evidence(log, `manual-mode quote: ${JSON.stringify(manual)}; footer ${JSON.stringify((await footer(page)).couriers)}`);
        const ours = manual.find(rate => JSON.stringify(rate).includes(option));
        expect(ours?.amount).toBe(12345);
        expect(manual.every(rate => rate.amount > 0)).toBe(true);
    } finally {
        await client.dispose();
        fixture('settings-restore', JSON.stringify(settings));

        if (carrier) {
            fixture('carrier-set', carrier.slug, String(carrier.is_enabled));
        }

        fixture('carrier-option-delete', option);
        evidence(log, `restored: active_shipping_provider ${JSON.stringify(fixture('setting', 'active_shipping_provider'))}, ${providerLine('shipping')}; ${carrier?.slug} is_enabled=${carrier ? fixture('carrier', carrier.slug).is_enabled : 'n/a'}; zone option deleted`);
    }
});

test('L3-026 payment switches and the active payment provider show at once in checkout and footer', async ({ page, browser, playwright, baseURL }) => {
    test.setTimeout(300_000);
    const log = 'l3-026-payment-switches.txt';
    evidence(log, `# L3-026 run ${new Date().toISOString()}`);
    const settings = fixture('settings-backup', 'active_payment_provider');
    const bri = fixture('payment-method', 'komerce-va-bri');
    evidence(log, `active_payment_provider before: ${JSON.stringify(settings)}; ${providerLine('payment')}; BRI VA ${JSON.stringify(bri)}`);
    const customer = fixture('customer');
    const product = fixture('product', 150000, 10);
    const client = await api(playwright, baseURL, customer.token);
    const context = await browser.newContext({ baseURL });
    const shop = await context.newPage();
    await adminLogin(page);

    const read = async (label: string) => {
        const apiMethods = ((await apiData(await client.get('/api/v1/checkout'))).payment_methods as Method[]).map(method => `${method.driver}:${method.slug ?? method.id}`);
        const webMethods = (((await inertiaProps(shop, '/checkout')).paymentOptions ?? []) as Method[]).map(method => `${method.driver}:${method.slug ?? method.id}`);
        const footerMethods = (await footer(page)).payments;
        evidence(log, `${label}: API ${JSON.stringify(apiMethods)} | web ${JSON.stringify(webMethods)} | footer ${JSON.stringify(footerMethods)}`);

        return { apiMethods, webMethods, footerMethods };
    };

    try {
        await addApiCart(client, product.id);
        await openCheckout(client);
        await customerLogin(shop, customer.email);
        await addWebCart(shop, product);

        const start = await read('start');
        expect(start.apiMethods.some(method => method.endsWith('komerce-va-bri') || method === `komerce:${bri.id}`)).toBe(true);
        expect(start.footerMethods).toContain('komerce-va-bri');

        await toggleRow(page, 'payment-methods', 'BRI Virtual Account', 'Komerce', false, () => fixture('payment-method', 'komerce-va-bri').is_enabled);
        const briOff = await read('BRI VA switched off');
        expect(briOff.apiMethods.join(' ')).not.toMatch(/komerce-va-bri|komerce:4\b/);
        expect(briOff.webMethods.join(' ')).not.toMatch(/komerce-va-bri|komerce:4\b/);
        expect(briOff.footerMethods).not.toContain('komerce-va-bri');
        expect(briOff.apiMethods.some(method => method.startsWith('komerce:'))).toBe(true);

        await switchProvider(page, 'payment-methods', 'none', 'payment');
        evidence(log, `payment provider switched to none: ${providerLine('payment')}`);
        const none = await read('provider none');
        expect(none.apiMethods.length).toBeGreaterThan(0);
        expect(none.apiMethods.every(method => method.startsWith('manual:'))).toBe(true);
        expect(none.webMethods.every(method => method.startsWith('manual:'))).toBe(true);
        expect(none.footerMethods.every((key: string) => !key.startsWith('komerce'))).toBe(true);

        await switchProvider(page, 'payment-methods', 'komerce', 'payment');
        evidence(log, `payment provider switched back to komerce: ${providerLine('payment')}`);
        const back = await read('provider komerce');
        expect(back.apiMethods.some(method => method.startsWith('komerce:'))).toBe(true);
        expect(back.footerMethods).toContain('komerce-va-bca');
        expect(back.footerMethods).not.toContain('komerce-va-bri');

        await toggleRow(page, 'payment-methods', 'BRI Virtual Account', 'Komerce', true, () => fixture('payment-method', 'komerce-va-bri').is_enabled);
        const briOn = await read('BRI VA switched on again');
        expect(briOn.footerMethods).toContain('komerce-va-bri');
        expect(briOn.apiMethods.join(' ')).toMatch(/komerce-va-bri|komerce:4\b/);
    } finally {
        await client.dispose();
        await context.close();
        fixture('settings-restore', JSON.stringify(settings));
        fixture('payment-method-set', 'komerce-va-bri', String(bri.is_enabled));
        evidence(log, `restored: active_payment_provider ${JSON.stringify(fixture('setting', 'active_payment_provider'))}, ${providerLine('payment')}; BRI VA is_enabled=${fixture('payment-method', 'komerce-va-bri').is_enabled}`);
    }
});
