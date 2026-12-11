import { expect, test } from '@playwright/test';

import { adminLogin, settingsUpdate } from '../l3/support';
import { evidence, fixture } from './support';

/**
 * L3-028: the cpanel legal editor (Shopper sh_legals) and the public legal routes
 * (LegalPageController, which reads mobile/lib/legal-content.json).
 */

const log = 'l3-028-legal.txt';

test('L3-028 public legal routes answer, and show what the cpanel legal editor saves or not', async ({ page, request }) => {
    evidence(log, `# L3-028 run ${new Date().toISOString()}`);
    const backup = fixture('legal-rows');
    evidence(log, `LegalContent today: ${JSON.stringify(fixture('legal-state'))} (outside local, /legal/* and /bantuan need publishable, /hapus-akun needs contact)`);
    const marker = `FV-LEGAL-${Date.now()}`;
    await adminLogin(page);

    try {
        await page.goto('/cpanel/setting/legal');
        await page.getByRole('navigation', { name: 'Tab' }).getByRole('button', { name: 'Syarat penggunaan' }).click();
        await expect(page.getByRole('heading', { name: 'Syarat penggunaan', level: 2 })).toBeVisible();
        const editor = page.getByRole('textbox', { name: 'Konten' }).filter({ visible: true }).first();
        await editor.click();
        await page.keyboard.press('ControlOrMeta+A');
        await page.keyboard.type(`Syarat penggunaan uji akhir ${marker}`);
        await settingsUpdate(page, () => page.getByRole('button', { name: 'Simpan' }).filter({ visible: true }).first().click());
        const rows = fixture('legal-rows') as { slug: string; title: string; content: string; is_enabled: boolean }[];
        const saved = rows.find(row => (row.content ?? '').includes(marker));
        expect(saved).toBeDefined();
        evidence(log, `cpanel /cpanel/setting/legal saved "Syarat penggunaan": sh_legals row ${JSON.stringify({ slug: saved?.slug, title: saved?.title, is_enabled: saved?.is_enabled })}`);

        for (const path of ['/legal/syarat-ketentuan', '/legal/kebijakan-privasi', '/bantuan', '/hapus-akun']) {
            const response = await request.get(path);
            const body = await response.text();
            const title = (/<title>([^<]*)<\/title>/.exec(body) ?? ['', ''])[1].trim();
            const draft = /class="draft"/.test(body);
            evidence(log, `GET ${path} -> ${response.status()} title="${title}" contains_marker=${body.includes(marker)} draft_notice=${draft}`);
            expect(response.status()).toBe(200);
            expect(body.length).toBeGreaterThan(500);
        }

        const terms = await (await request.get('/legal/syarat-ketentuan')).text();
        evidence(log, `public /legal/syarat-ketentuan shows the cpanel text: ${terms.includes(marker)}`);
        expect(terms).not.toContain(marker);
        evidence(log, 'reading: the public routes render mobile/lib/legal-content.json; the cpanel editor writes sh_legals, which no public route reads');
    } finally {
        fixture('legal-restore', JSON.stringify(backup));
        evidence(log, `sh_legals restored (${backup.length} rows)`);
    }
});
