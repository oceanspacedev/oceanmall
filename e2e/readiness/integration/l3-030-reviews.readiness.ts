import { expect, test } from '@playwright/test';
import type { APIRequestContext, Page } from '@playwright/test';

import { adminLogin, customerLogin, inertiaProps, settingsUpdate } from '../l3/support';
import { evidence, fixture } from './support';

/**
 * L3-030: a buyer writes a review on the PDP, it stays hidden until staff approve it in
 * /cpanel/reviews, a second buyer reports it from the PDP, it hides again and the report shows in
 * the review detail, staff clear the reports and approve it again.
 * The "delivered order" precondition is fixture data (fixtures.php delivered-purchase): the
 * sandbox cannot deliver a parcel. Every review step runs on the web, API and cpanel surfaces.
 */

const log = 'l3-030-reviews.txt';

async function visibility(shop: Page, api: APIRequestContext, slug: string, marker: string) {
    const pdp = (await inertiaProps(shop, `/shop/${slug}`)).reviews;
    const catalog = (await (await api.get(`/api/v1/catalog/products/${slug}`)).json()).data.reviews;
    const onPdp = JSON.stringify(pdp.items).includes(marker);
    const onApi = JSON.stringify(catalog.items).includes(marker);

    return { onPdp, onApi, pdpCount: pdp.totalCount, apiCount: catalog.count };
}

async function openReview(page: Page, marker: string) {
    await page.goto('/cpanel/reviews');
    const row = page.getByRole('row').filter({ hasText: marker }).first();
    const status = (await row.innerText()).replace(/\s+/g, ' ').trim();
    await row.getByRole('button', { name: 'Lihat' }).click();
    await expect(page.getByRole('button', { name: 'Close panel' })).toBeVisible();

    return status;
}

test('L3-030 review moderation and abuse report across PDP, API and cpanel', async ({ page, browser, playwright, baseURL }) => {
    test.setTimeout(240_000);
    const stamp = Date.now();
    const marker = `Ulasan uji akhir ${stamp}`;
    evidence(log, `# L3-030 run ${new Date().toISOString()}: review marker "${marker}"`);
    const buyer = fixture('delivered-purchase');
    const reporter = fixture('delivered-purchase');
    const slug = buyer.product.slug;
    evidence(log, `precondition (fixture): buyer ${buyer.customer.email} with completed order ${buyer.order} for ${buyer.product.name}; second buyer ${reporter.customer.email}`);
    const api = await playwright.request.newContext({ baseURL, extraHTTPHeaders: { Accept: 'application/json' } });
    const buyerContext = await browser.newContext({ baseURL });
    const reporterContext = await browser.newContext({ baseURL });

    try {
        const shop = await buyerContext.newPage();
        await customerLogin(shop, buyer.customer.email);
        await shop.goto(`/shop/${slug}`);
        await shop.getByRole('button', { name: '4 bintang' }).click();
        await shop.getByRole('textbox', { name: 'Judul (opsional)' }).fill('Uji akhir');
        await shop.getByRole('textbox', { name: 'Ulasan' }).fill(marker);
        await shop.getByRole('button', { name: 'Kirim ulasan' }).click();
        await expect(shop.getByText('Ulasan terkirim dan menunggu moderasi.').first()).toBeVisible();
        const review = fixture('review', buyer.product.id);
        evidence(log, `submitted on the PDP: ${JSON.stringify(review)}`);
        expect(review.approved).toBe(false);

        const pending = await visibility(shop, api, slug, marker);
        evidence(log, `before approval: ${JSON.stringify(pending)}`);
        expect(pending).toMatchObject({ onPdp: false, onApi: false });

        await adminLogin(page);
        evidence(log, `cpanel list row before approval: ${await openReview(page, marker)}`);
        await settingsUpdate(page, () => page.getByRole('button', { name: 'Perbarui' }).click());
        await expect.poll(() => fixture('review', buyer.product.id).approved).toBe(true);
        const approved = await visibility(shop, api, slug, marker);
        evidence(log, `approved in /cpanel/reviews ReviewDetail: ${JSON.stringify(approved)}`);
        expect(approved).toMatchObject({ onPdp: true, onApi: true });

        const other = await reporterContext.newPage();
        await customerLogin(other, reporter.customer.email);
        await other.goto(`/shop/${slug}`);
        const card = other.locator('main').locator('article, li, div').filter({ hasText: marker }).last();
        await card.getByRole('button', { name: 'Laporkan' }).click();
        await other.locator('main select').filter({ visible: true }).first().selectOption('Bahasa kasar atau tidak pantas');
        await other.getByRole('button', { name: 'Kirim laporan' }).click();
        await expect(other.getByText('Terima kasih, laporan ulasan sudah kami terima.').first()).toBeVisible();
        const reports = fixture('review-reports', review.id);
        const reported = await visibility(shop, api, slug, marker);
        evidence(log, `reported from the second buyer's PDP: reports ${JSON.stringify(reports)}; review approved=${fixture('review', buyer.product.id).approved}; ${JSON.stringify(reported)}`);
        expect(reports).toHaveLength(1);
        expect(reports[0].user_id).toBe(reporter.customer.id);
        expect(fixture('review', buyer.product.id).approved).toBe(false);
        expect(reported).toMatchObject({ onPdp: false, onApi: false });

        evidence(log, `cpanel list row after the report: ${await openReview(page, marker)}`);
        await expect(page.getByText('Laporan Pelanggan (1)')).toBeVisible();
        await expect(page.getByText('Bahasa kasar atau tidak pantas')).toBeVisible();
        evidence(log, 'ReviewDetail lists "Laporan Pelanggan (1)" with the reason "Bahasa kasar atau tidak pantas"');
        await settingsUpdate(page, () => page.getByRole('button', { name: 'Hapus daftar laporan' }).click());
        await expect.poll(() => fixture('review-reports', review.id).length).toBe(0);
        await settingsUpdate(page, () => page.getByRole('button', { name: 'Perbarui' }).click());
        await expect.poll(() => fixture('review', buyer.product.id).approved).toBe(true);
        const restored = await visibility(shop, api, slug, marker);
        evidence(log, `reports cleared and re-approved: reports ${JSON.stringify(fixture('review-reports', review.id))}; ${JSON.stringify(restored)}`);
        expect(restored).toMatchObject({ onPdp: true, onApi: true });
    } finally {
        await api.dispose();
        await buyerContext.close();
        await reporterContext.close();
    }
});
