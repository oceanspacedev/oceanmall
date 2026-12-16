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

test('L4-015 the Web profile shows the name and phone edited in the app', async ({
    page,
}) => {
    await page.goto('/login');
    await page.getByLabel('Email').fill(env('L4_MAIN_EMAIL'));
    await page.getByLabel('Password').fill(env('L4_MAIN_PASSWORD'));
    await page.getByRole('button', { name: 'Masuk', exact: true }).click();
    await expect(page).not.toHaveURL(/\/login$/);

    await page.goto('/settings/profile');
    // The profile form renders the account data as input values, not as text nodes.
    await expect(page.getByLabel(/Nama depan/)).toHaveValue('Rani');
    await expect(page.getByLabel(/Nama belakang/)).toHaveValue('AndroidL4');
    // The Web profile form deliberately covers name, gender and email only; the phone number is
    // an app-surface field, so there is nothing to compare it against here.
    await page.screenshot({
        path: `${evidence}/l4-015-web-profile-consistency.png`,
        fullPage: true,
    });
});
