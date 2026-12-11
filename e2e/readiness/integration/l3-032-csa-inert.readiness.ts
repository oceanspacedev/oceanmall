import { expect, test } from '@playwright/test';

import { addApiCart, adminLogin, apiData, openCheckout, placeOrder } from '../l3/support';
import { artisan, evidence, fixture } from './support';

/**
 * L3-032: with no CSA_BASE_URL / CSA_SECRET_KEY the CSA module stays inert on the candidate.
 * OrderPaid comes from `komerce:simulate-payment` (the real paid path, sandbox VA);
 * OrderCancelled from the customer's API cancel.
 */

const log = 'l3-032-csa-inert.txt';

test('L3-032 CSA screen, commands and order events stay inert without a CSA key', async ({ page, playwright, baseURL }) => {
    test.setTimeout(300_000);
    evidence(log, `# L3-032 run ${new Date().toISOString()}`);
    const configured = fixture('config', 'csa.base_url', 'csa.secret_key');
    expect(configured['csa.base_url']).toBe('');
    expect(configured['csa.secret_key']).toBe('');
    evidence(log, 'config csa.base_url and csa.secret_key are both empty');

    const before = fixture('csa-state');
    const settingsBackup = fixture('settings-backup', 'csa_settings');
    evidence(log, `before: ${JSON.stringify(before)}`);

    await adminLogin(page);

    try {
        const screen = await page.goto('/cpanel/integrations/csa');
        expect(screen?.status()).toBe(200);
        await expect(page.getByText('Belum Dikonfigurasi (.env)')).toBeVisible();
        await expect(page.getByRole('button', { name: 'Sinkronkan Tertunda' })).toHaveCount(0);
        evidence(log, 'GET /cpanel/integrations/csa 200, badge "Belum Dikonfigurasi (.env)", no "Sinkronkan Tertunda" button');

        // The button is hidden, so call the Livewire action the button would call.
        const called = page.waitForResponse(response => response.request().method() === 'POST' && /\/livewire[^/]*\/update$/.test(new URL(response.url()).pathname));
        await page.evaluate(() => {
            const livewire = (window as unknown as { Livewire: { all: () => { name: string; $wire: { call: (method: string) => Promise<unknown> } }[] } }).Livewire;
            const component = livewire.all().find(c => c.name === 'csa-integration-page');

            if (!component) {
                throw new Error('csa-integration-page component not found');
            }

            void component.$wire.call('syncPendingNow');
        });
        expect((await called).status()).toBe(200);
        await expect(page.getByText('Integrasi CSA belum aktif')).toBeVisible();
        evidence(log, 'syncPendingNow called through Livewire: HTTP 200, warning "Integrasi CSA belum aktif"');

        await page.getByRole('button', { name: 'Konfigurasi & Mapping Parameter' }).click();
        const saved = page.waitForResponse(response => response.request().method() === 'POST' && /\/livewire[^/]*\/update$/.test(new URL(response.url()).pathname));
        await page.getByRole('button', { name: 'Simpan Konfigurasi CSA' }).click();
        expect((await saved).status()).toBe(200);
        await expect(page.getByText('Konfigurasi & mapping CSA berhasil disimpan.')).toBeVisible();
        expect(fixture('csa-state').csa_settings_row).toBe(true);
        evidence(log, 'mapping saved: notification "Konfigurasi & mapping CSA berhasil disimpan.", csa_settings row present');

        const status = artisan('csa:status');
        evidence(log, '$ php artisan csa:status', status.trim());
        const pending = artisan('csa:sync-pending');
        evidence(log, '$ php artisan csa:sync-pending', pending.trim());
        expect(pending).toContain('nothing to do');

        const customer = fixture('customer');
        const product = fixture('product', 120000, 5);
        const api = await playwright.request.newContext({ baseURL, extraHTTPHeaders: { Authorization: `Bearer ${customer.token}`, Accept: 'application/json' } });

        try {
            await addApiCart(api, product.id);
            const paidOrder = await placeOrder(api, await openCheckout(api));
            const paid = artisan('komerce:simulate-payment', paidOrder.number);
            evidence(log, `$ php artisan komerce:simulate-payment ${paidOrder.number}`, paid.trim());
            expect(paid).toContain('payment=paid');

            await addApiCart(api, product.id);
            const cancelOrder = await placeOrder(api, await openCheckout(api));
            await apiData(await api.post(`/api/v1/orders/${cancelOrder.number}/cancel`, { data: { reason: 'L3-032 CSA inert check' } }));
            expect(fixture('order', cancelOrder.number).status).toBe('cancelled');
            evidence(log, `OrderPaid on ${paidOrder.number}, OrderCancelled on ${cancelOrder.number} (customer API cancel)`);

            await page.goto(`/cpanel/orders/${paidOrder.order_id}/detail`);
            await expect(page.getByText('Ringkasan pesanan').or(page.getByText(paidOrder.number)).first()).toBeVisible();
            await expect(page.getByText('Sinkronisasi CSA')).toHaveCount(0);
            evidence(log, `order detail ${paidOrder.number}: no "Sinkronisasi CSA" card`);
        } finally {
            await api.dispose();
        }

        // Give the queue worker time to run whatever the events queued.
        await page.waitForTimeout(8_000);
        const after = fixture('csa-state');
        evidence(log, `after: ${JSON.stringify(after)}`);
        expect(after.csa_sync_records).toBe(before.csa_sync_records);
        expect(after.queued_csa_jobs).toBe(0);
        expect(after.failed_csa_jobs).toBe(before.failed_csa_jobs);
        expect(after.failed_jobs).toBe(before.failed_jobs);
    } finally {
        fixture('settings-restore', JSON.stringify(settingsBackup));
        evidence(log, `csa_settings restored to ${JSON.stringify(settingsBackup)}`);
    }
});
