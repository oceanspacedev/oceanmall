import { writeFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const here = dirname(fileURLToPath(import.meta.url));
const evidence = resolve(
    here,
    '../../../docs/production-readiness/lanes/l4/evidence/web',
);

function env(name: string): string {
    const value = process.env[name];

    if (!value) {
        throw new Error(`${name} is required for this L4 step`);
    }

    return value;
}

test('L4-019 a Web password change revokes the mobile token', async ({
    page,
}) => {
    await page.goto('/login');
    await page.getByLabel('Email').fill(env('L4_PASSWORD_EMAIL'));
    await page.locator('#password').fill(env('L4_PASSWORD_CURRENT'));
    await page.getByRole('button', { name: /masuk/i }).click();
    await expect(page).not.toHaveURL(/\/login$/, { timeout: 20_000 });

    await page.goto('/settings/security');

    if (page.url().includes('/confirm-password')) {
        await page.locator('#password').fill(env('L4_PASSWORD_CURRENT'));
        await page.getByRole('button', { name: 'Konfirmasi' }).click();
        await expect(page).toHaveURL(/\/settings\/security/, { timeout: 20_000 });
    }

    await page.getByLabel('Password saat ini').fill(env('L4_PASSWORD_CURRENT'));
    await page
        .getByLabel('Password baru', { exact: true })
        .fill(env('L4_PASSWORD_NEXT'));
    await page.getByLabel('Konfirmasi password').fill(env('L4_PASSWORD_NEXT'));
    const updated = page.waitForResponse(
        (response) =>
            ['POST', 'PUT'].includes(response.request().method()) &&
            response.url().includes('/settings/password') &&
            response.status() < 400,
        { timeout: 20_000 },
    );
    await page.getByRole('button', { name: 'Simpan password' }).click();
    await updated;
    await expect(
        page.getByText('Password berhasil diperbarui.').first(),
    ).toBeVisible({
        timeout: 20_000,
    });
    await page.screenshot({
        path: `${evidence}/l4-019-web-password-changed.png`,
        fullPage: true,
    });
    writeFileSync(
        `${evidence}/l4-019-web-password-change.txt`,
        'Web settings/password update returned successfully; pair with the personal_access_tokens query before/after.\n',
    );
});
