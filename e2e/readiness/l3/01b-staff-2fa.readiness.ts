import { expect, test } from '@playwright/test';

import { fixture } from './support';

test.describe('L3 Staff 2FA Enforcement (requires SHOPPER_REQUIRE_TWO_FACTOR=true)', () => {
    test.skip(
        process.env.QA_REQUIRE_2FA !== '1',
        'Run with QA_REQUIRE_2FA=1 when SHOPPER_REQUIRE_TWO_FACTOR=true is enabled on target server',
    );

    test('L3-005 staff without 2FA redirected to /cpanel/profile, enables 2FA in UI, unlocks /cpanel/dashboard', async ({ page }) => {
        await page.goto('/cpanel/login', { waitUntil: 'networkidle' });
        await page.getByRole('textbox', { name: /email/i }).fill('l3-bare-manager@oceanmall.test');
        await page.locator('#form\\.password').fill('password123');
        await page.getByRole('button', { name: /masuk|sign in|login/i }).click();

        // Must be redirected to /cpanel/profile instead of dashboard
        await expect(page).toHaveURL(/\/cpanel\/profile/, { timeout: 25_000 });

        // 2FA setup section must be visible even though SHOPPER_ENABLED_TWO_FACTOR is unset
        const enableBtn = page.getByRole('button', { name: /aktifkan|enable/i }).first();
        await expect(enableBtn).toBeVisible({ timeout: 15_000 });

        // Trying to reach /cpanel/dashboard directly must bounce back to /cpanel/profile
        await page.goto('/cpanel/dashboard');
        await expect(page).toHaveURL(/\/cpanel\/profile/, { timeout: 15_000 });

        // Click Enable 2FA -> confirm password modal appears because 2fa_enabled is true
        await enableBtn.click();

        const modal = page.locator('.fi-modal-window').filter({ visible: true }).last();
        await expect(modal).toBeVisible({ timeout: 10_000 });
        await modal.locator('input[type="password"]').fill('password123');
        await modal.getByRole('button', { name: /konfirmasi|confirm/i }).click();

        // QR code / recovery codes / disable button indicates 2FA enabled
        await expect(
            page.getByRole('button', { name: /nonaktifkan|disable/i }).first(),
        ).toBeVisible({ timeout: 20_000 });

        // Saving the secret is not enough: the panel stays closed until a code from it is entered.
        await page.goto('/cpanel/dashboard');
        await expect(page).toHaveURL(/\/cpanel\/two-factor-challenge/, { timeout: 15_000 });
        await expect(page.locator('svg').first()).toBeVisible();
        await page.locator('#code').fill(fixture('staff-otp', 'l3-bare-manager@oceanmall.test').code);
        await page.getByRole('button', { name: 'Verifikasi' }).click();
        await expect(page).toHaveURL(/\/cpanel\/dashboard/, { timeout: 15_000 });
    });
});
