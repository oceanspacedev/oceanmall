import { expect, test } from '@playwright/test';

import { evidence, freshTotp } from './support';

/**
 * Staff two-factor at both sign-in doors, on a server running with the production switches.
 * Run through e2e/readiness/integration/staff-2fa.sh, which creates the throwaway
 * administrator, switches the server to APP_ENV=production, runs this spec, restores the
 * .env and deletes the user.
 */

const raw = process.env.QA_STAFF_2FA ?? '';
const staff = raw === '' ? null : (JSON.parse(raw) as { email: string; password: string; secret: string });
const log = 'step3-staff-2fa.txt';

test.describe.configure({ mode: 'serial' });
test.skip(staff === null, 'Run through e2e/readiness/integration/staff-2fa.sh');

test('storefront /login: the panel stays behind the code screen until a store code is entered', async ({ page }) => {
    const user = staff!;
    await page.goto('/login');
    await page.getByLabel('Email').fill(user.email);
    await page.locator('#password').fill(user.password);
    await page.getByRole('button', { name: /masuk/i }).click();
    await expect(page).not.toHaveURL(/\/login$/);
    evidence(log, `storefront: password accepted, now at ${new URL(page.url()).pathname}`);

    await page.goto('/cpanel/dashboard');
    await expect(page).toHaveURL(/\/cpanel\/two-factor-challenge$/);
    evidence(log, 'storefront: GET /cpanel/dashboard ends on /cpanel/two-factor-challenge');

    await page.goto('/cpanel/orders');
    await expect(page).toHaveURL(/\/cpanel\/two-factor-challenge$/);
    evidence(log, 'storefront: GET /cpanel/orders ends on /cpanel/two-factor-challenge');

    await page.locator('#code').fill('000000');
    await page.getByRole('button', { name: 'Verifikasi' }).click();
    await expect(page).toHaveURL(/\/cpanel\/two-factor-challenge$/);
    await page.goto('/cpanel/dashboard');
    await expect(page).toHaveURL(/\/cpanel\/two-factor-challenge$/);
    evidence(log, 'storefront: wrong code 000000 refused, panel still closed');

    await page.locator('#code').fill(await freshTotp(user.secret));
    await page.getByRole('button', { name: 'Verifikasi' }).click();
    await expect(page).toHaveURL(/\/cpanel\/dashboard$/);
    await expect(page.locator('body')).not.toContainText('Verifikasi dua langkah');
    evidence(log, 'storefront: store code accepted, /cpanel/dashboard open');
});

test('/cpanel/login: Shopper asks for the code before the panel opens', async ({ page }) => {
    const user = staff!;
    await page.goto('/cpanel/login');
    await page.getByRole('textbox', { name: /email/i }).fill(user.email);
    await page.locator('#form\\.password').fill(user.password);
    await page.getByRole('button', { name: /masuk|sign in|login/i }).click();

    const code = page.getByRole('textbox', { name: 'Kode', exact: true });
    await expect(code).toBeVisible();
    expect(new URL(page.url()).pathname).toBe('/cpanel/login');
    evidence(log, 'cpanel: password answered with the code field on /cpanel/login');

    const probe = await page.request.get('/cpanel/dashboard', { maxRedirects: 0 });
    expect(probe.status()).toBe(302);
    expect(probe.headers().location ?? '').toMatch(/\/cpanel\/login$/);
    evidence(log, `cpanel: GET /cpanel/dashboard before the code -> ${probe.status()} ${probe.headers().location}`);

    await code.fill(await freshTotp(user.secret));
    await page.getByRole('button', { name: 'Masuk', exact: true }).click();
    await expect(page).toHaveURL(/\/cpanel\/dashboard$/);
    await page.goto('/cpanel/orders');
    await expect(page).toHaveURL(/\/cpanel\/orders$/);
    evidence(log, 'cpanel: store code accepted, /cpanel/dashboard and /cpanel/orders open without a second code');
});
