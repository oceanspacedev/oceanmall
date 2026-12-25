import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';

const admin = {
    email: process.env.PLAYWRIGHT_ADMIN_EMAIL || 'admin@oceanmall.test',
    password: process.env.PLAYWRIGHT_ADMIN_PASSWORD || 'password123',
};

async function loginAsAdmin(page: Page): Promise<void> {
    await page.goto('/cpanel/login');
    await expect(page.getByRole('textbox', { name: /email/i })).toBeVisible({ timeout: 20_000 });
    await page.getByRole('textbox', { name: /email/i }).fill(admin.email);
    await page.locator('#form\\.password').fill(admin.password);
    await page.locator('#form\\.password').press('Enter');
    await expect(page).not.toHaveURL(/\/cpanel\/login/, { timeout: 30_000 });
}

test.describe('TC-UI-CPANEL — Shopper shipping (browser)', () => {
    test('TC-UI-CPANEL-001 admin login reaches dashboard @smoke', async ({ page }) => {
        await loginAsAdmin(page);
        await page.goto('/cpanel/dashboard');
        await expect(page).toHaveURL(/\/cpanel\/dashboard/);
        await expect(
            page.getByText(/dashboard|ringkasan|penjualan|orders/i).filter({ visible: true }).first(),
        ).toBeVisible({
            timeout: 20_000,
        });
    });

    test('TC-UI-CPANEL-002 shipments page does not show manual tracking CRUD', async ({ page }) => {
        await loginAsAdmin(page);
        await page.goto('/cpanel/orders/shipments');
        await expect(page).toHaveURL(/\/cpanel\/orders\/shipments/);
        await expect(
            page.getByText(/pengiriman|shipments/i).filter({ visible: true }).first(),
        ).toBeVisible({ timeout: 20_000 });
        await expect(page.getByPlaceholder('e.g. 1Z999AA10123456784')).toHaveCount(0);
        await expect(page.getByPlaceholder('https://your-tracking-url.com')).toHaveCount(0);
    });

    test('TC-UI-CPANEL-003 order detail shows RajaOngkir fulfillment, not typed labels', async ({ page }) => {
        await loginAsAdmin(page);
        await page.goto('/cpanel/orders');
        await expect(page).toHaveURL(/\/cpanel\/orders/);

        const firstOrder = page.locator('a[href*="/cpanel/orders/"][href*="/detail"]').first();

        if ((await firstOrder.count()) === 0) {
            test.info().annotations.push({
                type: 'note',
                description: 'No orders in local DB; skipped order-detail fulfillment check.',
            });

            return;
        }

        await firstOrder.click();
        await expect(page).toHaveURL(/\/cpanel\/orders\/.+\/detail/);
        await expect(
            page.getByText(/RajaOngkir|Komerce|Terbitkan Resi|Cetak Stiker|Menunggu pelunasan|Pengiriman|Buat Label|Belum terpenuhi|Shipments/i).first(),
        ).toBeVisible({ timeout: 20_000 });
        const hasProviderPanel = await page
            .getByText(/RajaOngkir|Komerce|Terbitkan Resi|Cetak Stiker/i)
            .first()
            .isVisible()
            .catch(() => false);

        if (hasProviderPanel) {
            await expect(page.getByPlaceholder('e.g. 1Z999AA10123456784')).toHaveCount(0);
        }
    });

    test('TC-UI-CPANEL-004 order detail fits a 390 px phone', async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        await loginAsAdmin(page);
        await page.goto('/cpanel/orders');

        const firstOrder = page.locator('.fi-ta-row').getByRole('button', { name: /lihat rincian|details/i }).first();

        if ((await firstOrder.count()) === 0) {
            test.info().annotations.push({
                type: 'note',
                description: 'No orders in local DB; skipped the order-detail width check.',
            });

            return;
        }

        await firstOrder.click();
        await expect(page).toHaveURL(/\/cpanel\/orders\/.+\/detail/, { timeout: 20_000 });
        const summary = page
            .locator('div.rounded-lg', { has: page.getByRole('heading', { name: /ringkasan pesanan|order summary/i }) })
            .last();
        await expect(summary).toBeVisible({ timeout: 20_000 });
        const box = await summary.boundingBox();

        expect((box?.x ?? 0) + (box?.width ?? Infinity)).toBeLessThanOrEqual(390);
    });
});
