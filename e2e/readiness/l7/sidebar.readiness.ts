import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';

async function staffLogin(page: Page, email: string): Promise<void> {
    await page.goto('/cpanel/login');
    await page.getByRole('textbox', { name: /email/i }).fill(email);
    await page.locator('#form\\.password').fill('password123');
    await page.locator('#form\\.password').press('Enter');
    await expect(page).toHaveURL(/\/cpanel\/dashboard/);
}

async function sidebarLinks(page: Page, label: string) {
    const response = await page.goto('/cpanel/dashboard');
    expect(response?.status()).toBe(200);
    const links = {
        orders: await page.locator('a[href$="/cpanel/orders"]').count(),
        finance: await page.locator('a[href$="/cpanel/reports/finance"]').count(),
    };
    console.log(label, links);

    return links;
}

test('L7-008 staff role changes keep the sidebar isolated on one worker', async ({ browser, baseURL }) => {
    const adminContext = await browser.newContext({ baseURL });
    const restrictedContext = await browser.newContext({ baseURL });
    const admin = await adminContext.newPage();
    const restricted = await restrictedContext.newPage();

    await staffLogin(admin, 'admin@oceanmall.test');
    const firstAdmin = await sidebarLinks(admin, 'administrator 1');
    expect(firstAdmin.orders).toBeGreaterThan(0);
    expect(firstAdmin.finance).toBeGreaterThan(0);

    await staffLogin(restricted, 'staff-restricted-l7@oceanmall.test');
    const restrictedLinks = await sidebarLinks(restricted, 'restricted staff');
    expect(restrictedLinks.orders).toBe(firstAdmin.orders);
    expect(restrictedLinks.finance).toBe(0);
    expect(await sidebarLinks(admin, 'administrator 2')).toEqual(firstAdmin);
});
