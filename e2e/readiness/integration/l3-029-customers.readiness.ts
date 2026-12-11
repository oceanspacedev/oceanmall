import { expect, test } from '@playwright/test';

import { adminLogin, settingsUpdate } from '../l3/support';
import { evidence, fixture } from './support';

/**
 * L3-029: staff browse, search and create a customer in /cpanel/customers, the customer signs in
 * on the API (Sanctum token) and on the web, staff open the detail page and anonymize the customer.
 */

const log = 'l3-029-customers.txt';

test('L3-029 create, find, view and anonymize a customer; tokens and sessions die with the identity', async ({ page, browser, playwright, baseURL }) => {
    test.setTimeout(240_000);
    const stamp = Date.now();
    const email = `fv-cust-${stamp}@example.com`;
    const password = `Rahasia-FV-${stamp}`;
    evidence(log, `# L3-029 run ${new Date().toISOString()}: ${email}`);
    await adminLogin(page);

    await page.goto('/cpanel/customers');
    const listed = Number(((await page.getByRole('status').filter({ hasText: /hasil/ }).first().innerText()).match(/\d+/) ?? ['0'])[0]);
    evidence(log, `/cpanel/customers lists ${listed} customers`);
    expect(listed).toBeGreaterThan(0);

    await page.goto('/cpanel/customers/create');
    await page.locator('#form\\.first_name').fill('Uji');
    await page.locator('#form\\.last_name').fill(`Akhir ${stamp}`);
    await page.locator('#form\\.email').fill(email);
    await page.locator('#form\\.phone_number').fill('081298765432');
    await page.locator('#form\\.password').fill(password);
    await page.locator('#form\\.password_confirmation').fill(password);
    await page.locator('#form\\.address\\.street_address').fill('Jl. Uji Akhir No. 29');
    await page.locator('#form\\.address\\.city').fill('Jakarta Selatan');
    await page.locator('#form\\.address\\.state').fill('DKI Jakarta');
    await page.locator('#form\\.address\\.postal_code').fill('12190');
    await page.getByRole('button', { name: 'Negara' }).click();
    await page.getByRole('combobox', { name: /Negara/i }).fill('Indonesia');
    await page.getByRole('option', { name: 'Indonesia', exact: true }).click({ timeout: 15_000 });
    await page.locator('#form\\.address\\.phone_number').fill('081298765432');
    await settingsUpdate(page, () => page.getByRole('button', { name: 'Simpan', exact: true }).click());
    await expect.poll(() => fixture('user-id', email), { timeout: 15_000 }).not.toBeNull();
    const id = fixture('user-id', email) as number;
    const created = fixture('user-state', id);
    evidence(log, `created in /cpanel/customers/create: ${JSON.stringify(created)}`);
    expect(created).toMatchObject({ email, first_name: 'Uji', phone_number: '081298765432', addresses: 1 });

    await page.goto('/cpanel/customers');
    await page.getByRole('searchbox', { name: 'Cari' }).fill(email);
    await expect(page.getByRole('cell', { name: email, exact: true })).toBeVisible();
    evidence(log, `search "${email}" finds the row`);

    const api = await playwright.request.newContext({ baseURL, extraHTTPHeaders: { Accept: 'application/json' } });
    const context = await browser.newContext({ baseURL });

    try {
        const login = await api.post('/api/v1/auth/login', { data: { email, password } });
        expect(login.status()).toBe(200);
        const body = await login.json();
        const token = (body.token ?? body.data?.token) as string;
        expect(token).toBeTruthy();
        const me = await api.get('/api/v1/auth/me', { headers: { Authorization: `Bearer ${token}` } });
        expect(me.status()).toBe(200);
        evidence(log, `API login 200, Sanctum token issued; GET /api/v1/auth/me -> ${me.status()}`);

        const shop = await context.newPage();
        await shop.goto('/login');
        await shop.getByLabel('Email').fill(email);
        await shop.locator('#password').fill(password);
        await shop.getByRole('button', { name: /masuk/i }).click();
        await expect(shop).not.toHaveURL(/\/login$/);
        const account = await shop.request.get('/account/orders', { maxRedirects: 0 });
        evidence(log, `web login ok, GET /account/orders -> ${account.status()}; state ${JSON.stringify(fixture('user-state', id))}`);
        expect(account.status()).toBe(200);

        await page.goto(`/cpanel/customers/${id}/show`);
        await expect(page.getByRole('heading', { name: `Uji Akhir ${stamp}` })).toBeVisible();
        await expect(page.locator('main')).toContainText(email);
        await page.getByRole('navigation', { name: 'Tab' }).getByRole('button', { name: 'Alamat' }).click();
        await expect(page.locator('main')).toContainText('Jl. Uji Akhir No. 29');
        evidence(log, `/cpanel/customers/${id}/show shows name, email and the address`);

        await page.getByRole('button', { name: 'Anonimkan pelanggan' }).click();
        const modal = page.locator('.fi-modal-window').filter({ visible: true }).last();
        await expect(modal).toBeVisible();
        evidence(log, `anonymize modal: ${(await modal.innerText()).replace(/\s+/g, ' ').trim()}`);
        await settingsUpdate(page, () => modal.getByRole('button').filter({ hasText: /ya|anonim|konfirmasi/i }).last().click());
        await expect(page).toHaveURL(/\/cpanel\/customers$/);

        const after = fixture('user-state', id);
        evidence(log, `after anonymize: ${JSON.stringify(after)}`);
        expect(after.email).toMatch(/@anonymized\.local$/);
        expect(after.first_name).not.toBe('Uji');
        expect(after.last_name).not.toContain(String(stamp));
        expect(after.phone_number).toBeNull();
        expect(after.addresses).toBe(0);
        expect(after.tokens).toBe(0);
        expect(after.sessions).toBe(0);

        const meAfter = await api.get('/api/v1/auth/me', { headers: { Authorization: `Bearer ${token}` } });
        const accountAfter = await shop.request.get('/account/orders', { maxRedirects: 0 });
        const loginAgain = await api.post('/api/v1/auth/login', { data: { email, password } });
        evidence(log, `old token GET /api/v1/auth/me -> ${meAfter.status()}; old web session GET /account/orders -> ${accountAfter.status()} ${accountAfter.headers().location ?? ''}; API login with the old email -> ${loginAgain.status()}`);
        expect(meAfter.status()).toBe(401);
        // D-FV-002: the session lives in Redis (README production stack) and still ends.
        expect(accountAfter.status(), 'the anonymized customer\'s web session must be signed out').toBe(302);
        const pageAfter = await shop.request.get('/account/orders');
        const landed = new URL(pageAfter.url()).pathname;
        evidence(log, `old web session lands on ${landed} (session.driver=${fixture('config', 'session.driver')['session.driver']})`);
        expect(landed).toBe('/login');
        expect(loginAgain.status()).toBe(422);

        await page.getByRole('searchbox', { name: 'Cari' }).fill(email);
        await expect(page.getByRole('cell', { name: email, exact: true })).toHaveCount(0);
        evidence(log, `search "${email}" finds nothing after anonymize`);
    } finally {
        await api.dispose();
        await context.close();
    }
});
