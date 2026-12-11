import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';

// Run against Octane started with --workers=1 so every request below lands on
// the same worker. staff-restricted-l7 holds only `access_dashboard`.
async function staffLogin(page: Page, email: string): Promise<void> {
    await page.goto('/cpanel/login');
    await page.getByRole('textbox', { name: /email/i }).fill(email);
    await page.locator('#form\\.password').fill('password123');
    await page.locator('#form\\.password').press('Enter');
    await expect(page).toHaveURL(/\/cpanel\/dashboard/);
}

// The links of each sidebar <nav> (desktop and mobile), dashboard widgets left out.
async function sidebar(page: Page): Promise<string[][]> {
    const response = await page.goto('/cpanel/dashboard');
    expect(response?.status()).toBe(200);

    return page.locator('nav.sh-si-nav').evaluateAll((navs) => navs.map((nav) => Array.from(nav.querySelectorAll('a[href]'))
        .map((link) => new URL(link.getAttribute('href') ?? '', location.href).pathname)));
}

test('L7-008 each staff member gets their own sidebar on one worker', async ({ browser, baseURL }) => {
    const restricted = await (await browser.newContext({ baseURL })).newPage();
    const admin = await (await browser.newContext({ baseURL })).newPage();

    await staffLogin(restricted, 'staff-restricted-l7@oceanmall.test');
    const restrictedFirst = await sidebar(restricted);
    expect(restrictedFirst.flat()).not.toContain('/cpanel/reports/finance');

    await staffLogin(admin, 'admin@oceanmall.test');
    const adminFirst = await sidebar(admin);
    expect(adminFirst[0]).toEqual(expect.arrayContaining(['/cpanel/orders', '/cpanel/customers', '/cpanel/reports/finance']));
    expect(new Set(adminFirst[0]).size).toBe(adminFirst[0].length);

    for (let round = 1; round <= 3; round++) {
        expect(await sidebar(restricted)).toEqual(restrictedFirst);
        expect(await sidebar(admin)).toEqual(adminFirst);
    }

    console.log('restricted:', restrictedFirst.map((links) => links.length), '| administrator:', adminFirst.map((links) => links.length));
});
