import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';

const adminCreds = {
    email: process.env.PLAYWRIGHT_ADMIN_EMAIL || 'admin@oceanmall.test',
    password: process.env.PLAYWRIGHT_ADMIN_PASSWORD || 'password123',
};

const customerCreds = {
    email: process.env.PLAYWRIGHT_EMAIL || 'customer@oceanmall.test',
    password: process.env.PLAYWRIGHT_PASSWORD || 'password123',
};

const bareManagerCreds = {
    email: 'l3-bare-manager@oceanmall.test',
    password: 'password123',
};

const scopedManagerCreds = {
    email: 'l3-scoped-manager@oceanmall.test',
    password: 'password123',
};

async function loginCpanel(page: Page, email: string, password: string): Promise<void> {
    await page.goto('/cpanel/login', { waitUntil: 'networkidle' });
    await expect(page.getByRole('textbox', { name: /email/i })).toBeVisible({ timeout: 20_000 });
    await page.getByRole('textbox', { name: /email/i }).fill(email);
    await page.locator('#form\\.password').fill(password);
    await page.getByRole('button', { name: /masuk|sign in|login/i }).click();
}

async function loginStorefront(page: Page, email: string, password: string): Promise<void> {
    await page.goto('/login');
    await page.getByLabel('Email').fill(email);
    await page.locator('#password').fill(password);
    await page.getByRole('button', { name: /masuk/i }).click();
    await expect(page).not.toHaveURL(/\/login$/, { timeout: 20_000 });
}

test.describe('L3 Roles, Permissions & Staff Lifecycle (browser)', () => {
    test('L3-001 guest and storefront customer cannot access /cpanel', async ({ browser }) => {
        const guestCtx = await browser.newContext();
        const guestPage = await guestCtx.newPage();

        await guestPage.goto('/cpanel/dashboard');
        await expect(guestPage).toHaveURL(/\/cpanel\/login/);

        // Customer credentials must be rejected at /cpanel/login
        await loginCpanel(guestPage, customerCreds.email, customerCreds.password);
        await expect(guestPage).toHaveURL(/\/cpanel\/login/);
        await expect(
            guestPage.getByText(/cannot access|tidak bisa masuk|tidak dapat mengakses|unauthorized/i).first(),
        ).toBeVisible({ timeout: 15_000 });

        await guestCtx.close();

        // Signed-in storefront customer redirected away from /cpanel/* to /dashboard
        const custCtx = await browser.newContext();
        const custPage = await custCtx.newPage();

        await loginStorefront(custPage, customerCreds.email, customerCreds.password);

        for (const path of [
            '/cpanel/dashboard',
            '/cpanel/products',
            '/cpanel/setting/team',
            '/cpanel/orders/1/invoice',
            '/cpanel/reports/finance/export',
        ]) {
            await custPage.goto(path);
            await expect(custPage).toHaveURL(/\/dashboard$/);
        }

        const jsonRes = await custPage.request.get('/cpanel/products', {
            headers: { Accept: 'application/json' },
        });
        expect(jsonRes.status()).toBe(403);

        await custCtx.close();
    });

    test('L3-002 bare manager sees dashboard without finance or recent orders and gets forbidden on restricted routes', async ({ page }) => {
        await loginCpanel(page, bareManagerCreds.email, bareManagerCreds.password);
        await expect(page).toHaveURL(/\/cpanel\/dashboard/, { timeout: 25_000 });

        await expect(page.getByText(/Laporan Keuangan & PPN/i)).toHaveCount(0);
        await expect(page.getByText(/Pesanan Terbaru/i)).toHaveCount(0);

        await page.goto('/cpanel/profile');
        await expect(page).toHaveURL(/\/cpanel\/profile/);

        for (const restricted of [
            '/cpanel/products',
            '/cpanel/orders',
            '/cpanel/customers',
            '/cpanel/discounts',
            '/cpanel/setting',
            '/cpanel/setting/team',
            '/cpanel/reports/finance',
            '/cpanel/orders/1/invoice',
            '/cpanel/integrations/csa',
        ]) {
            await page.goto(restricted);
            await expect(page).toHaveURL(/\/cpanel\/forbidden/, { timeout: 15_000 });
        }
    });

    test('L3-003 scoped manager sees permitted views only and hidden admin actions are absent', async ({ page }) => {
        await loginCpanel(page, scopedManagerCreds.email, scopedManagerCreds.password);
        await expect(page).toHaveURL(/\/cpanel\/dashboard/, { timeout: 25_000 });

        await page.goto('/cpanel/products');
        await expect(page).toHaveURL(/\/cpanel\/products/);

        await page.goto('/cpanel/setting/team');
        await expect(page).toHaveURL(/\/cpanel\/setting\/team/);
        await expect(page.getByText('admin@oceanmall.test')).toBeVisible({ timeout: 15_000 });
        await expect(page.getByRole('button', { name: /^Suspend$/i })).toHaveCount(0);

        // Forbidden routes remain blocked
        await page.goto('/cpanel/orders');
        await expect(page).toHaveURL(/\/cpanel\/forbidden/);

        await page.goto('/cpanel/reports/finance');
        await expect(page).toHaveURL(/\/cpanel\/forbidden/);
    });

    test('L3-004 admin views /cpanel/setting/team, suspends and unsuspends staff, and suspended staff is blocked', async ({ browser }) => {
        const adminCtx = await browser.newContext();
        const adminPage = await adminCtx.newPage();

        await loginCpanel(adminPage, adminCreds.email, adminCreds.password);
        await expect(adminPage).toHaveURL(/\/cpanel\/dashboard/, { timeout: 25_000 });

        await adminPage.goto('/cpanel/setting/team');
        await expect(adminPage).toHaveURL(/\/cpanel\/setting\/team/);
        await expect(adminPage.getByText(bareManagerCreds.email)).toBeVisible({ timeout: 15_000 });

        // Find bare manager row and click Suspend
        const bareRow = adminPage.locator('tr', { hasText: bareManagerCreds.email });
        await expect(bareRow).toBeVisible();
        await bareRow.getByRole('button', { name: /Suspend/i }).click();

        const modalDialog = adminPage.locator('.fi-modal-window').filter({ visible: true }).last();
        await expect(modalDialog).toBeVisible({ timeout: 10_000 });
        await modalDialog.getByRole('button', { name: /Konfirmasi|Confirm|Kirim|Submit|Ya|Suspend/i }).last().click();

        await expect(bareRow.getByText(/Disuspend/i)).toBeVisible({ timeout: 15_000 });

        // Verify suspended manager cannot sign in at /cpanel/login
        const mgrCtx = await browser.newContext();
        const mgrPage = await mgrCtx.newPage();

        await loginCpanel(mgrPage, bareManagerCreds.email, bareManagerCreds.password);
        await expect(mgrPage).toHaveURL(/\/cpanel\/login/);
        await expect(
            mgrPage.getByText(/suspended|disuspend/i).first(),
        ).toBeVisible({ timeout: 15_000 });

        await mgrCtx.close();

        // Unsuspend bare manager so environment stays clean
        await bareRow.getByRole('button', { name: /Aktifkan/i }).click();
        const unsuspendDialog = adminPage.locator('.fi-modal-window').filter({ visible: true }).last();
        await expect(unsuspendDialog).toBeVisible({ timeout: 10_000 });
        await unsuspendDialog.getByRole('button', { name: /Konfirmasi|Confirm|Kirim|Submit|Ya|Aktifkan/i }).last().click();

        await expect(bareRow.getByText(/^Aktif$/i).last()).toBeVisible({ timeout: 15_000 });

        await adminCtx.close();
    });
});
