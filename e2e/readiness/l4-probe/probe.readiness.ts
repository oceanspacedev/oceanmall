import { writeFileSync } from 'node:fs';
import { test } from '@playwright/test';

const out = process.env.PROBE_OUT ?? '/tmp/probe';

test('probe web checkout', async ({ page }) => {
    await page.goto('/login');
    await page.getByLabel('Email').fill(process.env.PROBE_EMAIL ?? 'customer@oceanmall.test');
    await page.locator('#password').fill(process.env.PROBE_PASSWORD ?? 'password123');
    await page.getByRole('button', { name: /masuk/i }).click();
    await page.waitForURL((u) => !u.pathname.endsWith('/login'));

    if (process.env.PROBE_ADD) {
        await page.goto(process.env.PROBE_ADD);
        await page.locator('main').getByRole('button', { name: /tambah ke keranjang/i }).first().click();
        await page.waitForTimeout(2000);
    }

    for (const path of (process.env.PROBE_PATHS ?? '/cart,/checkout,/account/addresses').split(',')) {
        await page.goto(path);
        await page.waitForLoadState('networkidle');
        writeFileSync(`${out}${path.replaceAll('/', '_')}.aria.txt`, await page.locator('body').ariaSnapshot());
        await page.screenshot({ path: `${out}${path.replaceAll('/', '_')}.png`, fullPage: true });
    }
});
