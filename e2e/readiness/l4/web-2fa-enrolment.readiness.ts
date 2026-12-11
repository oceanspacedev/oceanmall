import { createHmac } from 'node:crypto';
import { writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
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

function base32Decode(input: string): Buffer {
    const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    const clean = input.replace(/[^A-Z2-7]/gi, '').toUpperCase();
    const bits = clean
        .split('')
        .map((ch) => alphabet.indexOf(ch).toString(2).padStart(5, '0'))
        .join('');
    const bytes: number[] = [];

    for (let i = 0; i + 8 <= bits.length; i += 8) {
        bytes.push(parseInt(bits.slice(i, i + 8), 2));
    }

    return Buffer.from(bytes);
}

export function totp(secret: string, stepSeconds = 30, offset = 0): string {
    const key = base32Decode(secret);
    const counter = Math.floor(Date.now() / 1000 / stepSeconds) + offset;
    const buf = Buffer.alloc(8);
    buf.writeBigUInt64BE(BigInt(counter));
    const hmac = createHmac('sha1', key).update(buf).digest();
    const off = hmac[hmac.length - 1] & 0xf;
    const code =
        ((hmac[off] & 0x7f) << 24) |
        (hmac[off + 1] << 16) |
        (hmac[off + 2] << 8) |
        hmac[off + 3];

    return String(code % 1_000_000).padStart(6, '0');
}

test('L4-006 enable two-step verification on the Web and keep the secret for the app test', async ({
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
        await expect(page).toHaveURL(/\/settings\/security/, {
            timeout: 20_000,
        });
    }

    await page.getByRole('button', { name: /aktifkan 2fa/i }).click();
    const keyInput = page.locator('input[readonly]');
    await expect(keyInput).toBeVisible({ timeout: 20_000 });
    const secret = (await keyInput.inputValue()).replace(/\s+/g, '');
    expect(secret.length).toBeGreaterThan(8);

    await page.getByRole('button', { name: 'Lanjut' }).click();
    // The OTP control is a pin input: focus it and type the current TOTP.
    const otp = page.locator('input[data-input-otp], input[autocomplete="one-time-code"]').first();

    if (await otp.count()) {
        await otp.click();
    } else {
        await page.locator('div').filter({ hasText: 'Verifikasi kode' }).last().click();
    }

    await page.keyboard.type(totp(secret), { delay: 40 });
    await page.getByRole('button', { name: 'Konfirmasi' }).click();

    await expect(
        page.getByText(/2FA aktif|kode pemulihan/i).first(),
    ).toBeVisible({ timeout: 20_000 });

    // Harvest the recovery codes shown after confirmation.
    const bodyText = await page.locator('body').innerText();
    const codes = bodyText.match(/\b[a-z0-9]{10,11}\b/gi) ?? [];

    writeFileSync(
        `${tmpdir()}/l4-2fa-secret`,
        // The secret is test data for the disposable lane account, not a production credential.
        `user: ${env('L4_PASSWORD_EMAIL')}\ntotp_secret: ${secret}\nrecovery_candidates: ${codes.join(' ')}\n`,
    );
    await page.screenshot({ path: `${evidence}/l4-006-2fa-enabled.png`, fullPage: true });
});
