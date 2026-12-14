import { execFileSync } from 'node:child_process';

import { expect } from '@playwright/test';
import type { APIRequestContext, APIResponse, Page } from '@playwright/test';

export function fixture(operation: string, ...args: (string | number)[]) {
    return JSON.parse(execFileSync('php', ['e2e/readiness/l3/fixtures.php', operation, ...args.map(String)], { encoding: 'utf8' }));
}

export async function adminLogin(page: Page): Promise<void> {
    await page.goto('/cpanel/login');
    await page.getByRole('textbox', { name: /email/i }).fill('admin@oceanmall.test');
    await page.locator('#form\\.password').fill('password123');
    await page.getByRole('button', { name: /masuk|sign in|login/i }).click();
    await expect(page).toHaveURL(/\/cpanel\/dashboard/, { timeout: 25_000 });
}

export async function customerLogin(page: Page, email: string): Promise<void> {
    await page.goto('/login');
    await page.getByLabel('Email').fill(email);
    await page.locator('#password').fill('password');
    await page.getByRole('button', { name: /masuk/i }).click();
    await expect(page).not.toHaveURL(/\/login$/);
}

export async function apiData(response: APIResponse, status = 200) {
    expect(response.status(), `HTTP ${response.status()} ${response.url()}`).toBe(status);

    return (await response.json()).data;
}

export function storefrontAddress() {
    return {
        first_name: 'L3',
        last_name: 'Readiness',
        street_address: 'Jl. Medan Merdeka Utara No. 1',
        postal_code: '10110',
        city: 'Jakarta Pusat',
        state: 'DKI Jakarta',
        phone_number: '081234567890',
        destination_id: '17601',
        destination_driver: 'rajaongkir',
        destination_label: 'Gambir, Jakarta Pusat',
        latitude: -6.1754,
        longitude: 106.8272,
    };
}

export async function addApiCart(api: APIRequestContext, productId: number, quantity = 1) {
    return apiData(await api.post('/api/v1/cart/items', { data: { product_id: productId, quantity, replace: true } }));
}

export async function addWebCart(page: Page, product: { slug: string; name: string }) {
    await page.goto(`/shop/${product.slug}`);
    const add = page.locator('main').getByRole('button', { name: /tambah ke keranjang/i });
    await expect(add).toBeEnabled();
    const added = page.waitForResponse(response => response.request().method() === 'POST' && new URL(response.url()).pathname === '/cart');
    await add.click();
    expect((await added).status()).toBe(302);
    await page.goto('/cart');
    await expect(page.locator('main')).toContainText(product.name);
}

export async function settingsUpdate(page: Page, action: () => Promise<void>): Promise<void> {
    const request = page.waitForResponse(response => response.request().method() === 'POST' && /\/livewire[^/]*\/update$/.test(new URL(response.url()).pathname));
    await action();
    expect((await request).status()).toBe(200);
}

export async function warehousePin(page: Page): Promise<void> {
    const inventory = fixture('inventory');
    await page.goto(`/cpanel/setting/locations/${inventory.id}/edit`);
    const latitude = page.locator('input[id$=".latitude"]');
    const longitude = page.locator('input[id$=".longitude"]');
    await latitude.fill('-6.732');
    await longitude.fill('108.552');
    await settingsUpdate(page, () => page.locator('form[wire\\:submit="store"]').getByRole('button', { name: /simpan|save/i }).click());
    await expect.poll(() => Number(fixture('inventory').latitude)).toBe(-6.732);
    expect(Number(fixture('inventory').longitude)).toBe(108.552);
}

export async function inertiaProps(page: Page, path: string) {
    const response = await page.request.get(path);
    expect(response.status()).toBe(200);
    const data = (await response.text()).match(/<script data-page="app" type="application\/json">([^]*?)<\/script>/);
    expect(data?.[1]).toBeDefined();

    return JSON.parse(data?.[1] ?? '').props;
}

export async function selectFilamentOption(page: Page, field: string, name: string): Promise<void> {
    const select = page.locator(`[id$=".${field}"]`);
    const trigger = select.locator('.fi-select-input-btn, [role="combobox"]').first();
    await trigger.click();
    await page.getByRole('option', { name, exact: true }).filter({ visible: true }).click();
}

export async function openCheckout(api: APIRequestContext) {
    return apiData(await api.post('/api/v1/checkout/shipping-address', { data: storefrontAddress() }));
}

export async function placeOrder(api: APIRequestContext, checkout: { shipping_rates: { service_code: string; amount: number }[]; payment_methods: { id: number; driver: string; payment_type: string }[] }) {
    const rate = checkout.shipping_rates[0];
    expect(rate).toBeDefined();
    await apiData(await api.post('/api/v1/checkout/shipping-option', { data: { service_code: rate.service_code } }));
    const method = checkout.payment_methods.find(option => option.driver === 'komerce' && option.payment_type === 'bank_transfer');
    expect(method).toBeDefined();

    return apiData(await api.post('/api/v1/checkout/place-order', { data: { payment_method_id: method?.id } }), 201);
}
