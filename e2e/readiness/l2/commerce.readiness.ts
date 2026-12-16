import { execFileSync } from 'node:child_process';
import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
import { loginAsCustomer, selectFirstAvailableVariantIfNeeded } from '../../helpers/qa';

const baseURL = process.env.QA_BASE_URL ?? 'http://127.0.0.1:8120';
test.use({ baseURL });

async function loginStaff(page: Page, email = 'admin@oceanmall.test'): Promise<void> {
    await page.goto('/cpanel/login', { waitUntil: 'load' });
    await page.waitForFunction(() => Reflect.has(window, 'Livewire'));
    await page.getByRole('textbox', { name: /email/i }).fill(email);
    await page.locator('#form\\.password').fill('password123');
    await page.locator('#form\\.password').press('Enter');
    await expect(page).toHaveURL(/\/cpanel\/dashboard/);
}

test('L2-001 configure warehouse and manual transfer', async ({ page }) => {
    await loginStaff(page);
    await page.goto('/cpanel/setting/locations/1/edit');
    await page.getByLabel(/latitude/i).fill('-6.70755');
    await page.getByLabel(/longitude/i).fill('108.53307');
    await page.getByRole('button', { name: /simpan|save/i }).click();
    await expect(page).toHaveURL(/\/cpanel\/setting\/locations$/);
    await page.goto('/cpanel/setting/locations/1/edit');
    await expect(page.getByLabel(/latitude/i)).toHaveValue('-6.70755');

    await page.goto('/cpanel/setting/payment-methods');
    const transfer = page.getByRole('row', { name: /Transfer Bank Manual/i });
    const enabled = transfer.getByRole('switch');
    await expect(enabled).toBeVisible();

    if (await enabled.getAttribute('aria-checked') === 'false') {
        await enabled.click();
    }

    await expect(enabled).toHaveAttribute('aria-checked', 'true');

    await page.goto('/cpanel/setting/zones?zone=1');
    await expect(page.getByRole('heading', { name: 'Indonesia (ID)' })).toBeVisible();
    await page.getByRole('button', { name: 'Edit', exact: true }).first().click();
    const methods = page.getByRole('combobox', { name: /metode pembayaran/i });
    await expect(methods).toBeVisible();

    if (!await methods.getByRole('button', { name: 'Remove Transfer Bank Manual' }).count()) {
        await methods.click();
        await page.getByRole('option', { name: 'Transfer Bank Manual', exact: true }).click();
        await page.getByRole('button', { name: 'Simpan', exact: true }).click();
        await expect(methods).not.toBeVisible();
    }

    await page.reload();
    await expect(page.locator('main').getByText(/Bayar Di Tempat.*Transfer Bank Manual/i)).toBeVisible();
});

async function checkout(page: Page, courier: RegExp, method: RegExp | string, quantity = 1, coupon = false, authenticate = loginAsCustomer): Promise<string> {
    await page.context().grantPermissions(['geolocation']);
    await page.context().setGeolocation({ latitude: -6.9175, longitude: 107.6191 });
    await authenticate(page);
    await page.goto('/cart');
    const clear = page.getByRole('button', { name: 'Kosongkan' });

    if (await clear.isVisible()) {
        page.once('dialog', (dialog) => dialog.accept());
        await clear.click();
        await expect(page.getByText(/keranjang masih kosong/i)).toBeVisible();
    }

    await page.goto('/shop/oraimo-candyline-3-kabel-data-60w-ocd-153cl');
    await selectFirstAvailableVariantIfNeeded(page);
    await Promise.all([
        page.waitForResponse((response) => response.request().method() === 'POST' && new URL(response.url()).pathname === '/cart'),
        page.getByRole('button', { name: /tambah ke keranjang/i }).first().click(),
    ]);
    await page.goto('/cart');
    await expect(page.locator('main').getByRole('heading', { name: 'Keranjang (1)' })).toBeVisible();

    if (quantity === 2) {
        await page.getByRole('button', { name: 'Tambah', exact: true }).click();
        await expect(page.locator('main').getByRole('heading', { name: 'Keranjang (2)' })).toBeVisible();
    }

    if (coupon) {
        await page.getByLabel('Kode kupon').fill('OCEAN10');
        await page.getByRole('button', { name: 'Terapkan', exact: true }).click();
        await expect(page.getByText('Kupon diterapkan', { exact: true })).toBeVisible();
    }

    await page.goto('/checkout');
    const saved = page.locator('label').filter({ hasText: 'Jl. Asia Afrika No. 1' }).first();
    const shippingStep = page.getByRole('button', { name: 'Lanjut ke pembayaran' });

    if (await shippingStep.count() === 0) {
        if (await saved.isVisible()) {
            await saved.click();
        } else {
            await page.locator('#first_name').fill('QA');
            await page.locator('#last_name').fill('Finance');
            await page.locator('#street_address').fill('Jl. Asia Afrika No. 1');
            await page.locator('#phone_number').fill('081234567890');
            await page.locator('#destination_search').fill('Braga');
            await page.getByRole('button', { name: /braga.*bandung|bandung.*braga/i }).first().click();
            await page.getByRole('button', { name: 'Gunakan lokasi saya' }).click();
            await expect(page.getByText(/-6\.9175.*107\.6191/)).toBeVisible();
            await page.getByRole('button', { name: 'Lanjut ke pengiriman' }).click();
        }
    }

    const rates = page.locator('main label').filter({ has: page.locator('input[type=radio]') });
    await expect(rates.first()).toBeVisible({ timeout: 45_000 });
    console.log((await rates.allTextContents()).map((rate) => rate.trim()));

    if (method instanceof RegExp && method.test('Bayar di tempat (COD)')) {
        await rates.filter({ hasText: /Lion Parcel.*Tidak bisa COD/i }).first().click();
        await shippingStep.click();
        await expect(page.getByText(/kurir yang dipilih tidak mendukung/i)).toBeVisible();
        await expect(page.getByRole('radio', { name: /Bayar di tempat \(COD\)/i })).toBeDisabled();
        await page.getByRole('button', { name: /Ongkir$/ }).click();
    }

    await rates.filter({ hasText: courier }).first().click();
    await page.getByRole('button', { name: 'Lanjut ke pembayaran' }).click();
    await page.locator('main').getByText(method, { exact: true }).first().click();
    await page.getByRole('button', { name: 'Buat pesanan' }).click();
    await expect(page).toHaveURL(/checkout\/success/);
    await expect(page.getByText(/ORD-[A-Z0-9-]+/).first()).toBeVisible();
    const orderId = new URL(page.url()).pathname.split('/').at(-1) ?? '';
    expect(orderId).toMatch(/^\d+$/);

    return orderId;
}

test('L2-002 L2-003 L2-006 L2-016 L2-020 book and cancel a COD order', async ({ page, browser }) => {
    const courier = process.env.QA_L2_COD_COURIER === 'spx' ? /SPXSTD/i : /J&T.*EZ/i;
    const orderId = process.env.QA_L2_BOOKING_ORDER ?? await checkout(page, courier, /Bayar di tempat \(COD\)/i, 1, true);
    const warehouse = await browser.newPage({ baseURL });

    try {
        await loginStaff(warehouse);
        await warehouse.goto(`/cpanel/orders/${orderId}/detail`);
        const pending = state(orderId);
        expect(pending).toContain('"payment_status":"pending"');
        const pickup = warehouse.getByRole('button', { name: /Daftarkan & Pickup Komerce|Request Pickup Komerce|Request Pickup Kurir/i }).first();
        await pickup.click({ timeout: 12_000 });
        await expect.poll(() => state(orderId)).toMatch(/"external_reference":"KOM[^"]+"/);
        const booking = state(orderId, 'sandbox');
        expect(booking).toContain('"payment_method":"COD"');
        expect(booking).toContain('"cod_value":261100');
        expect(booking).toContain('"grand_total":261100');
        console.log('After sandbox booking and pickup request:', booking);
        await warehouse.reload();
        const pickupScheduled = warehouse.getByText(/Pickup kurir sudah dijadwalkan/i);

        if (booking.includes('Komerce pickup failed')) {
            await expect(warehouse.getByText(/Komerce pickup failed/i).first()).toBeVisible();
            await expect(pickupScheduled).toHaveCount(0);
            console.log('Warehouse saw the pickup failure without a scheduled-pickup banner.');
        } else {
            expect(booking).toContain('"order_status":"Dipacking"');
            await expect(pickupScheduled).toBeVisible();
        }


        await warehouse.getByLabel('Catatan internal').fill('QA CS membatalkan pesanan sesuai permintaan pelanggan.');
        await warehouse.getByRole('button', { name: 'Simpan Catatan' }).click();
        await expect(warehouse.getByText('QA CS membatalkan pesanan sesuai permintaan pelanggan.', { exact: true }).first()).toBeVisible();
        await warehouse.getByRole('button', { name: 'Tindakan lainnya', exact: true }).click();
        await warehouse.getByText('Batalkan Pesanan', { exact: true }).click();
        await warehouse.getByLabel('Alasan Pembatalan').fill('Pelanggan meminta pembatalan sebelum pickup');
        await warehouse.locator('.fi-modal-window button[type=submit]:visible').click({ timeout: 8000 });
        await expect.poll(() => state(orderId)).toContain('"status":"cancelled"');
        const result = state(orderId, 'sandbox');
        expect(result).toContain('"order_status":"Batal"');
        expect(result).toContain('"payment_status":"voided"');
        expect(result).toContain('"discount_id":null');
        expect(result).toMatch(/"event":"[^"]+","quantity":1/);
        console.log('After CS cancellation:', result);

        const customer = await browser.newPage({ baseURL });

        try {
            await loginAsCustomer(customer);
            await customer.goto(`/account/orders/${orderId}`);
            await expect(customer.getByText(/dibatalkan/i).first()).toBeVisible();
            await expect(customer.getByText('QA CS membatalkan pesanan sesuai permintaan pelanggan.')).toHaveCount(0);
        } finally {
            await customer.close();
        }
    } finally {
        await warehouse.close();
    }
});

function state(orderId: string, mode = ''): string {
    return execFileSync('php', ['e2e/readiness/l2/state.php', orderId, mode], { encoding: 'utf8' }).trim();
}

test('L2-004 local delivery scans and COD remittance', async ({ page, browser }) => {
    const orderId = process.env.QA_L2_COD_ORDER ?? '51';
    const before = state(orderId);
    expect(before).toContain('"payment_status":"pending"');
    const orderNumber = /"number":"([^"]+)"/.exec(before)?.[1] ?? '';
    expect(orderNumber).toMatch(/^ORD-/);
    await loginStaff(page);
    await page.goto(`/cpanel/orders/${orderId}/detail`);
    const generateAwb = page.getByRole('button', { name: 'Terbitkan Resi Simulasi' });

    if (await generateAwb.isVisible()) {
        await generateAwb.click();
        await expect(generateAwb).not.toBeVisible();
    }

    const scanPickup = page.getByRole('button', { name: /Kurir Scan Jemput/i });

    if (await scanPickup.isVisible()) {
        await scanPickup.click();
        await expect(scanPickup).not.toBeVisible();
    }

    await page.reload();
    await page.getByRole('button', { name: /Kurir Scan Selesai Antar/i }).click({ timeout: 15_000 });
    await expect(page.getByText('Paket Selesai Diantar (Delivered)', { exact: true })).toBeVisible();
    const delivered = state(orderId);
    expect(delivered).toContain('"shipping_status":"delivered"');
    expect(delivered).toContain('"payment_status":"pending"');

    const customer = await browser.newPage({ baseURL });

    try {
        await loginAsCustomer(customer);
        await customer.goto(`/account/orders/${orderId}`);
        await expect(customer.getByText(/menunggu konfirmasi penyelesaian/i)).toBeVisible();

        await page.goto('/cpanel/reports/finance');
        await page.getByRole('button', { name: 'Settlement & COD', exact: true }).click();
        const row = page.getByRole('row').filter({ hasText: orderNumber });
        await expect(row).toContainText('Belum Disetor');
        await row.getByRole('button', { name: 'Catat Lunas COD' }).click();
        await expect(row).toContainText('Lunas');
        await expect(row).not.toContainText('Belum Disetor');
        await customer.reload();
        await expect(customer.getByText(/pesanan selesai/i)).toBeVisible();
        const remitted = state(orderId);
        expect(remitted).toContain('"payment_status":"paid"');
        expect(remitted).toMatch(/"invoice_number":"[^"]+"/);
        expect(remitted.match(/"type":"capture"/g)).toHaveLength(1);
        console.log('Before simulated scan:', before);
        console.log('After local courier simulation:', delivered);
        console.log('After admin remittance:', remitted);
    } finally {
        await customer.close();
    }
});

const receipt = {
    name: 'l2-transfer.png',
    mimeType: 'image/png',
    buffer: Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+ip1sAAAAASUVORK5CYII=', 'base64'),
};

async function uploadProof(page: Page, amount: number, name: string): Promise<void> {
    await page.getByPlaceholder('Bank pengirim (mis. BCA)').fill('BCA');
    await page.getByPlaceholder('Nama pemilik rekening').fill('QA Finance');
    await page.getByPlaceholder('Nominal transfer').fill(String(amount));
    await page.locator('input[type=file]').setInputFiles({ ...receipt, name });
    await page.getByRole('button', { name: 'Unggah bukti transfer' }).click();
    await expect(page.getByText(`${name} · Status: pending`, { exact: true }).first()).toBeVisible();
}

test('L2-007 L2-008 manual transfer with wrong proof and recovery', async ({ page, browser }) => {
    page.setDefaultTimeout(15_000);
    const orderId = process.env.QA_L2_TRANSFER_ORDER ?? await checkout(page, /Kurir Toko/i, 'Transfer Bank Manual', 2);
    const pending = state(orderId);
    const amount = Number(/"price_amount":(\d+)/.exec(pending)?.[1]);
    expect(amount).toBeGreaterThan(1);
    await page.goto(`/account/orders/${orderId}`);
    await uploadProof(page, amount - 1, 'l2-wrong.png');

    const staff = await browser.newPage({ baseURL });

    try {
        await loginStaff(staff);
        await staff.goto(`/cpanel/orders/${orderId}/detail`);
        await staff.getByRole('button', { name: /Setujui & Lunas/i }).first().click();
        await expect(staff.getByText(/nominal transfer.*tidak cocok/i)).toBeVisible();
        expect(state(orderId)).toContain('"payment_status":"pending"');

        await staff.getByPlaceholder(/alasan penolakan/i).fill('Nominal berbeda dari tagihan.');
        await staff.getByRole('button', { name: 'Tolak', exact: true }).first().click();
        await expect(staff.getByText('rejected', { exact: true })).toBeVisible();

        await page.reload();
        await uploadProof(page, amount, receipt.name);
        const file = await page.getByRole('link', { name: 'Lihat bukti' }).first().getAttribute('href');
        expect((await page.request.get(file ?? '')).headers()['content-type']).toBe('image/png');

        await staff.reload();
        await staff.getByRole('button', { name: /Setujui & Lunas/i }).first().click();
        await expect(staff.getByText(/bukti transfer disetujui/i).first()).toBeVisible();
        const paid = state(orderId);
        expect(paid).toContain('"payment_status":"paid"');
        expect(paid).toMatch(/"invoice_number":"[^"]+"/);
        expect(paid.match(/"type":"capture"/g)).toHaveLength(1);
        console.log(paid);
    } finally {
        await staff.close();
    }
});

test('L2-018 manager access with the seeded role only', async ({ page }) => {
    await loginStaff(page, 'l2-manager@oceanmall.test');

    for (const path of [
        '/cpanel/orders',
        '/cpanel/orders/51/detail',
        '/cpanel/orders/shipments',
        '/cpanel/orders/payment-proofs',
        '/cpanel/orders/returns',
        '/cpanel/orders/disputes',
        '/cpanel/reports/finance',
        '/cpanel/reports/finance/export?tab=margin&format=csv',
    ]) {
        const response = await page.request.get(path, { maxRedirects: 0 });
        expect(response.status(), path).toBe(302);
        expect(response.headers().location, path).toMatch(/\/cpanel\/forbidden$/);
        console.log(response.status(), path, 'redirects to /cpanel/forbidden');
    }
});

test('L2-009 warehouse enters AWB and customer confirms receipt', async ({ page, browser }) => {
    const orderId = process.env.QA_L2_TRANSFER_ORDER ?? '52';
    const awb = `L2-AWB-${orderId}`;
    await loginStaff(page);
    await page.goto(`/cpanel/orders/${orderId}/detail`);
    await page.getByRole('button', { name: 'Buat Label Pengiriman', exact: true }).click({ timeout: 15_000 });
    await page.getByLabel('Nomor resi', { exact: true }).fill(awb);
    await page.getByLabel('URL Pelacakan', { exact: true }).fill(`https://example.com/track/${awb}`);
    await page.getByRole('button', { name: /simpan|buat label/i }).last().click();
    await expect.poll(() => state(orderId)).toContain(`"awb":"${awb}"`);

    const customer = await browser.newPage({ baseURL });

    try {
        await loginAsCustomer(customer);
        await customer.goto(`/account/orders/${orderId}`);
        await expect(customer.getByText(awb, { exact: true }).first()).toBeVisible();
        await customer.getByRole('button', { name: 'Tandai sudah diterima' }).click();
        await expect(customer.getByText(/pesanan selesai/i)).toBeVisible();
        const invoice = await customer.request.get(`/account/orders/${orderId}/invoice`);
        expect(invoice.ok()).toBe(true);
        expect(await invoice.text()).toMatch(/INV-\d{6}-\d{5}/);
        console.log(state(orderId));
    } finally {
        await customer.close();
    }
});

async function recordRefund(page: Page, amount: number, reference: string): Promise<void> {
    await page.getByLabel('Nominal Refund').fill(String(amount));
    await page.getByLabel('Alasan Refund').fill('Klaim QA');
    await page.getByLabel('Referensi Transfer').fill(reference);
    await page.getByRole('button', { name: 'Catat Refund', exact: true }).click();
}

test('L2-012 record a partial refund and reject an over-refund', async ({ page, browser }) => {
    const orderId = process.env.QA_L2_TRANSFER_ORDER ?? '52';
    await loginStaff(page);
    await page.goto(`/cpanel/orders/${orderId}/detail`);
    await recordRefund(page, 100_000, 'L2-REFUND-PARTIAL');
    await expect(page.getByText(/Refund berhasil dicatat/i)).toBeVisible();
    const partial = state(orderId);
    expect(partial).toContain('"payment_status":"partially_refunded"');

    await recordRefund(page, 1_000_000, 'L2-REFUND-OVER');
    await expect(page.getByText(/melebihi nilai pesanan/i)).toBeVisible();
    expect(state(orderId)).not.toContain('L2-REFUND-OVER');

    const customer = await browser.newPage({ baseURL });

    try {
        await loginAsCustomer(customer);
        await customer.goto(`/account/orders/${orderId}`);
        await expect(customer.getByText('Sudah direfund')).toBeVisible();
        await expect(customer.getByText(/100\.000/).last()).toBeVisible();
        console.log(partial);
    } finally {
        await customer.close();
    }
});

test('L2-014 L2-015 report tabs and eight finance exports', async ({ page }, testInfo) => {
    await loginStaff(page);
    await page.goto('/cpanel/reports/finance');
    await expect(page.getByRole('heading', { name: /Laporan Keuangan.*Settlement/i })).toBeVisible();

    for (const [tab, label] of [
        ['margin', 'Keuangan & Margin'],
        ['ppn', 'PPN Keluaran 11%'],
        ['promo', 'Promo ROI'],
        ['settlement', 'Settlement & COD'],
    ]) {
        await page.getByRole('button', { name: label, exact: true }).click();

        for (const [format, linkName] of [['csv', 'Ekspor CSV'], ['xlsx', 'Ekspor Excel (.xlsx)']]) {
            const link = page.getByRole('link', { name: linkName, exact: true });
            await expect(link).toHaveAttribute('href', new RegExp(`tab=${tab}[&]`));
            const [download] = await Promise.all([page.waitForEvent('download'), link.click()]);
            await download.saveAs(testInfo.outputPath(`${tab}.${format}`));
        }
    }

    const reconciliation = execFileSync('php', [
        'e2e/readiness/l2/reconcile.php',
        testInfo.outputDir,
        process.env.QA_L2_RECONCILE_ORDERS ?? '51,52',
    ], { encoding: 'utf8' });
    console.log(reconciliation);
    expect(reconciliation).toContain('Reconciled all eight exports');

    for (const [path, heading] of [
        ['/cpanel/orders/payment-proofs', 'Verifikasi Transfer Bank Manual'],
        ['/cpanel/orders/returns', 'Daftar Retur & RMA'],
        ['/cpanel/orders/disputes', 'Antrean Sengketa Pembayaran'],
    ]) {
        await page.goto(path);
        await expect(page.getByRole('heading', { name: heading, exact: true })).toBeVisible();
        console.log('Opened:', heading);
    }

});

test('L2-010 L2-012 approve a partial return, restock, and refund the balance', async ({ page, browser }) => {
    const orderId = process.env.QA_L2_TRANSFER_ORDER ?? '52';
    await loginStaff(page);
    await page.goto(`/cpanel/orders/${orderId}/detail`);
    await page.getByRole('button', { name: 'Setujui', exact: true }).click();
    await expect(page.getByText('approved', { exact: true }).last()).toBeVisible();
    await page.getByRole('button', { name: 'Barang Diterima & Restock', exact: true }).click();
    await expect(page.getByText('restocked', { exact: true })).toBeVisible();
    const restocked = state(orderId);
    expect(restocked).toContain('"shipping_status":"partially_returned"');
    expect(restocked).toMatch(/"event":"rma_restock","quantity":1/);
    const remaining = Number(/"price_amount":(\d+)/.exec(restocked)?.[1]) - 100_000;
    await recordRefund(page, remaining, 'L2-REFUND-BALANCE');
    await expect(page.getByText(/Refund berhasil dicatat/i)).toBeVisible();
    const refunded = state(orderId);
    expect(refunded).toContain('"payment_status":"refunded"');
    expect(refunded.match(/"event":"rma_restock"/g)).toHaveLength(1);

    const customer = await browser.newPage({ baseURL });

    try {
        await loginAsCustomer(customer);
        await customer.goto(`/account/orders/${orderId}`);
        await expect(customer.getByText('Sudah direfund')).toBeVisible();
        await expect(customer.getByText(/Kabel rusak \(restocked\)/)).toBeVisible();
        console.log('After one-unit restock:', restocked);
        console.log('After balance refunded:', refunded);
    } finally {
        await customer.close();
    }
});

test('L2-008 L2-013 duplicate receipt and refund on a coupon order', async ({ page, browser }) => {
    const orderId = process.env.QA_L2_COUPON_ORDER ?? await checkout(page, /Kurir Toko/i, 'Transfer Bank Manual', 1, true);
    const pending = state(orderId);
    const amount = Number(/"price_amount":(\d+)/.exec(pending)?.[1]);
    const couponUses = /"coupon_uses":(\d+)/.exec(pending)?.[1] ?? '';
    expect(pending).toMatch(/"discount_id":\d+/);

    if (!pending.includes('l2-original.png')) {
        await page.goto(`/account/orders/${orderId}`);
        await uploadProof(page, amount, 'l2-original.png');
        await uploadProof(page, amount - 1, 'l2-duplicate.png');
    }

    const staff = await browser.newPage({ baseURL });

    try {
        await loginStaff(staff, 'l2-manager-finance@oceanmall.test');
        await staff.goto(`/cpanel/orders/${orderId}/detail`);
        const original = staff.getByRole('link', { name: 'Lihat Bukti (l2-original.png)', exact: true }).locator('xpath=ancestor::div[.//button[contains(normalize-space(.), "Setujui & Lunas")]][1]');
        await original.getByRole('button', { name: /Setujui & Lunas/i }).click();
        await expect(staff.getByText(/bukti transfer disetujui/i).first()).toBeVisible();
        const duplicate = staff.getByRole('link', { name: 'Lihat Bukti (l2-duplicate.png)', exact: true }).locator('xpath=ancestor::div[.//button[contains(normalize-space(.), "Setujui & Lunas")]][1]');
        await duplicate.getByRole('button', { name: /Setujui & Lunas/i }).click();
        await expect(staff.getByText(/pesanan sudah lunas/i)).toBeVisible();
        const before = state(orderId);
        expect(before.match(/"type":"capture"/g)).toHaveLength(1);
        expect(before).toMatch(/"status":"pending","original_name":"l2-duplicate.png"/);

        await recordRefund(staff, 10000, 'L2-COUPON-REFUND');
        await expect(staff.getByText(/Refund berhasil dicatat/i)).toBeVisible();
        const after = state(orderId);
        expect(after).toContain(`"coupon_uses":${couponUses}`);
        expect(after).toMatch(/"discount_id":\d+/);
        expect(after).not.toContain('"event":"rma_restock"');
        console.log('Paid coupon order with second receipt:', before);
        console.log('After partial refund:', after);
    } finally {
        await staff.close();
    }
});

test('L2-011 rejects a return and enforces the seven-day window', async ({ page, browser }) => {
    const orderId = process.env.QA_L2_COD_ORDER ?? '51';
    await loginAsCustomer(page);
    await page.goto(`/account/orders/${orderId}`);
    await page.getByRole('button', { name: 'Ajukan retur' }).click();
    await page.getByPlaceholder('Alasan retur').fill('Perubahan pilihan');
    await page.getByRole('button', { name: 'Kirim pengajuan retur' }).click();
    await expect(page.getByText(/Perubahan pilihan \(requested\)/)).toBeVisible();

    const staff = await browser.newPage({ baseURL });

    try {
        await loginStaff(staff);
        await staff.goto(`/cpanel/orders/${orderId}/detail`);
        await staff.getByRole('button', { name: 'Tolak', exact: true }).click();
        await expect(staff.getByText('rejected', { exact: true }).last()).toBeVisible();
        await page.reload();
        await expect(page.getByText(/Perubahan pilihan \(rejected\)/)).toBeVisible();
        await expect(page.getByText('Ditolak oleh tim CS.')).toBeVisible();
        const aged = state(orderId, 'age-return-order');
        await page.reload();
        await expect(page.getByRole('button', { name: 'Ajukan retur' })).toHaveCount(0);
        expect(aged).not.toContain('rma_restock');
        console.log('Return rejected. Aged order eight days to verify expiry:', aged);
    } finally {
        await staff.close();
    }
});

test('L2-017 deletes a disposable customer and preserves paid history', async ({ page, browser }) => {
    const email = 'l2-delete@oceanmall.test';
    state('0', 'seed-delete-customer');
    const orderId = await checkout(page, /Kurir Toko/i, 'Transfer Bank Manual', 1, false, async (customer) => {
        await customer.goto('/login');
        await customer.getByLabel('Email').fill(email);
        await customer.locator('#password').fill('password123');
        await customer.getByRole('button', { name: /masuk/i }).click();
        await expect(customer).not.toHaveURL(/\/login$/);
    });
    const total = Number(/"price_amount":(\d+)/.exec(state(orderId, 'delete-customer'))?.[1]);
    await page.goto(`/account/orders/${orderId}`);
    await uploadProof(page, total, 'l2-deletion-order.png');

    const staff = await browser.newPage({ baseURL });

    try {
        await loginStaff(staff);
        await staff.goto(`/cpanel/orders/${orderId}/detail`);
        await staff.getByRole('button', { name: /Setujui & Lunas/i }).click();
        await expect(staff.getByText(/bukti transfer disetujui/i).first()).toBeVisible();
        await staff.getByRole('button', { name: 'Buat Label Pengiriman', exact: true }).click();
        await staff.getByLabel('Nomor resi', { exact: true }).fill(`L2-AWB-${orderId}`);
        await staff.getByLabel('URL Pelacakan', { exact: true }).fill(`https://example.com/track/${orderId}`);
        await staff.getByRole('button', { name: /simpan|buat label/i }).last().click();
        await expect.poll(() => state(orderId, 'delete-customer')).toContain(`"awb":"L2-AWB-${orderId}"`);
        await page.reload();
        await page.getByRole('button', { name: 'Tandai sudah diterima' }).click();
        await expect(page.getByText(/pesanan selesai/i)).toBeVisible();

        await page.goto('/settings/profile');
        await page.getByRole('button', { name: 'Hapus akun', exact: true }).click();
        await page.locator('#delete_password').fill('password123');
        await page.getByRole('dialog').getByRole('button', { name: 'Hapus akun', exact: true }).click();
        await expect(page).toHaveURL(/127\.0\.0\.1:8120\/$/);
        await page.goto('/account/orders');
        await expect(page).toHaveURL(/\/login$/);

        const retained = state(orderId, 'retained');
        expect(retained).toContain('"customer_id":null');
        expect(retained).toContain('"payment_status":"paid"');
        const invoiceNumber = /"invoice_number":"([^"]+)"/.exec(retained)?.[1] ?? '';
        expect(invoiceNumber).toMatch(/^INV-/);
        await staff.reload();
        await expect(staff.getByText(/Buku Besar Refund/)).toBeVisible();
        const csv = await staff.request.get('/cpanel/reports/finance/export?tab=margin&format=csv');
        expect(await csv.text()).toContain(invoiceNumber);
        console.log(retained);
    } finally {
        await staff.close();
    }
});

test('L2-018 granted operations manager can write notes and fulfil but cannot export finance', async ({ page }) => {
    const orderId = process.env.QA_L2_COUPON_ORDER ?? '54';
    await loginStaff(page, 'l2-manager-ops@oceanmall.test');
    await page.goto('/cpanel/orders');
    await expect(page).toHaveURL(/\/cpanel\/orders(?:\?|$)/);
    await page.goto('/cpanel/orders/returns');
    await expect(page).toHaveURL(/\/cpanel\/orders\/returns/);

    await page.goto('/cpanel/reports/finance');
    await expect(page).toHaveURL(/\/cpanel\/forbidden/);
    const exportResponse = await page.request.get('/cpanel/reports/finance/export', { maxRedirects: 0 });
    expect(exportResponse.headers().location).toMatch(/\/cpanel\/forbidden$/);

    await page.goto(`/cpanel/orders/${orderId}/detail`);
    await page.getByLabel('Catatan internal').fill('QA Manager: siapkan pengiriman manual.');
    await page.getByRole('button', { name: 'Simpan Catatan' }).click();
    await expect(page.getByText('QA Manager: siapkan pengiriman manual.', { exact: true }).first()).toBeVisible();
    await page.getByRole('button', { name: 'Buat Label Pengiriman', exact: true }).click();
    await page.getByLabel('Nomor resi', { exact: true }).fill(`L2-MANAGER-${orderId}`);
    await page.getByLabel('URL Pelacakan', { exact: true }).fill(`https://example.com/track/${orderId}`);
    await page.getByRole('button', { name: /simpan|buat label/i }).last().click();
    await expect.poll(() => state(orderId)).toContain(`"awb":"L2-MANAGER-${orderId}"`);
    console.log('Manager with order permissions:', state(orderId));
});

test('L2-002 mixed parcels require every courier to support COD', async ({ page }) => {
    state('0', 'seed-split-stock');

    try {
        await loginAsCustomer(page);
        await page.goto('/cart');
        const clear = page.getByRole('button', { name: 'Kosongkan', exact: true });

        if (await clear.isVisible()) {
            page.once('dialog', (dialog) => dialog.accept());
            await clear.click();
            await expect(page.getByText(/keranjang masih kosong/i)).toBeVisible();
        }

        for (const slug of [
            'oraimo-candyline-3-kabel-data-60w-ocd-153cl',
            'oraimo-car-charger-highway-15-dual-output-15-5w-occ-1152',
        ]) {
            await page.goto(`/shop/${slug}`);
            await selectFirstAvailableVariantIfNeeded(page);
            await Promise.all([
                page.waitForResponse((response) => response.request().method() === 'POST' && new URL(response.url()).pathname === '/cart'),
                page.getByRole('button', { name: /tambah ke keranjang/i }).first().click(),
            ]);
        }

        await page.goto('/checkout');
        const saved = page.locator('label').filter({ hasText: 'Jl. Asia Afrika No. 1' }).first();
        const shippingStep = page.getByRole('button', { name: 'Lanjut ke pembayaran', exact: true });

        if (await saved.isVisible()) {
            await saved.click();
        }

        const first = page.locator('[data-slot=card]').filter({ has: page.getByText('Paket 1', { exact: true }) }).first();
        const second = page.locator('[data-slot=card]').filter({ has: page.getByText('Paket 2', { exact: true }) }).first();
        await expect(first).toBeVisible();
        await expect(second).toBeVisible();
        await first.locator('label').filter({ hasText: /J&T.*EZ/ }).click();
        await second.locator('label').filter({ hasText: /Lion Parcel.*Tidak bisa COD/i }).click();
        await shippingStep.click();

        const cod = page.getByRole('radio', { name: /Bayar di tempat \(COD\)/i });
        await expect(cod).toBeDisabled();
        await page.getByRole('button', { name: /Ongkir$/ }).click();
        await second.locator('label').filter({ hasText: /J&T.*EZ/ }).click();
        await shippingStep.click();
        await expect(cod).toBeEnabled();
        console.log('Braga, Bandung. J&T EZ + Lion Parcel REGPACK disabled COD. J&T EZ for both parcels enabled COD.');
    } finally {
        console.log(state('0', 'restore-split-stock'));
        await page.goto('/cart');
        const clear = page.getByRole('button', { name: 'Kosongkan', exact: true });

        if (await clear.isVisible()) {
            page.once('dialog', (dialog) => dialog.accept());
            await clear.click();
            await expect(page.getByText(/keranjang masih kosong/i)).toBeVisible();
        }
    }
});

test('L2-019 observes whether the first staff note reopens an expired return', async ({ page, browser }) => {
    const orderId = process.env.QA_L2_COD_ORDER ?? '51';
    state(orderId, 'age-return-order');
    await loginAsCustomer(page);
    await page.goto(`/account/orders/${orderId}`);
    await expect(page.getByRole('button', { name: 'Ajukan retur' })).toHaveCount(0);

    const staff = await browser.newPage({ baseURL });

    try {
        await loginStaff(staff);
        await staff.goto(`/cpanel/orders/${orderId}/detail`);
        await staff.getByLabel('Catatan internal').fill('QA CS: catatan di luar periode retur.');
        await staff.getByRole('button', { name: 'Simpan Catatan' }).click();
        await expect(staff.getByText('QA CS: catatan di luar periode retur.', { exact: true }).first()).toBeVisible();
        await page.reload();
        await expect(page.getByRole('button', { name: 'Ajukan retur' })).toHaveCount(0);
    } finally {
        await staff.close();
    }
});
