import { execFileSync } from 'node:child_process';

import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';

const baseURL = process.env.QA_BASE_URL ?? 'http://127.0.0.1:8120';
test.use({ baseURL });

function state(orderId: number, mode = ''): Record<string, unknown> {
    const args = ['e2e/readiness/l2/state.php', String(orderId)];

    if (mode !== '') {
        args.push(mode);
    }

    return JSON.parse(execFileSync('php', args, { encoding: 'utf8' }));
}

async function loginStaff(page: Page): Promise<void> {
    await page.goto('/cpanel/login', { waitUntil: 'load' });
    await page.waitForFunction(() => Reflect.has(window, 'Livewire'));
    await page.getByRole('textbox', { name: /email/i }).fill('admin@oceanmall.test');
    await page.locator('#form\\.password').fill('password123');
    await page.locator('#form\\.password').press('Enter');
    await expect(page).toHaveURL(/\/cpanel\/dashboard/);
}

test('L2-008 a second proof stays pending after a partial refund', async ({ page }) => {
    const seeded = JSON.parse(execFileSync('php', ['e2e/readiness/l2/state.php', '0', 'seed-partial-refund-proof'], { encoding: 'utf8' }));
    expect(seeded.payment_status).toBe('partially_refunded');
    expect(seeded.captures).toBe(1);

    await loginStaff(page);
    await page.goto('/cpanel/orders/payment-proofs');
    const row = page.getByRole('row', { name: new RegExp(seeded.number) }).filter({ hasText: 'readiness-second.jpg' });
    await expect(row).toBeVisible();
    await row.getByRole('button', { name: 'Setujui' }).click();

    const modal = page.locator('.fi-modal-window').filter({ visible: true }).last();
    await expect(modal).toBeVisible();
    await modal.getByLabel('Nominal Diverifikasi').fill('250000');
    await modal.getByLabel('Referensi Mutasi Bank (Opsional)').fill('READINESS-2');
    await modal.getByRole('button', { name: /setujui|simpan|submit|kirim/i }).last().click();

    await expect(page.getByText('sudah lunas').last()).toBeVisible();

    const after = state(seeded.order_id);
    const proofs = after.proofs as { id: number; status: string }[];
    const second = proofs.find((proof) => proof.id === seeded.second_proof_id);
    expect(second?.status).toBe('pending');
    expect((after.order as { payment_status: string }).payment_status).toBe('partially_refunded');
    expect((after.transactions as { type: string }[]).filter((row) => row.type === 'capture')).toHaveLength(1);
});
