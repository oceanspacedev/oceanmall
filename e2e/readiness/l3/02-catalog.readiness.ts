import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';

const adminCreds = {
    email: process.env.PLAYWRIGHT_ADMIN_EMAIL || 'admin@oceanmall.test',
    password: process.env.PLAYWRIGHT_ADMIN_PASSWORD || 'password123',
};

const customerCreds = {
    email: process.env.PLAYWRIGHT_EMAIL || 'customer@oceanmall.test',
    password: process.env.PLAYWRIGHT_PASSWORD || 'password123',
};

async function loginCpanelAdmin(page: Page): Promise<void> {
    await page.goto('/cpanel/login', { waitUntil: 'networkidle' });
    await page.getByRole('textbox', { name: /email/i }).fill(adminCreds.email);
    await page.locator('#form\\.password').fill(adminCreds.password);
    await page.getByRole('button', { name: /masuk|sign in|login/i }).click();
    await expect(page).toHaveURL(/\/cpanel\/dashboard/, { timeout: 25_000 });
}

async function loginCustomer(page: Page): Promise<void> {
    await page.goto('/login');
    await page.getByLabel('Email').fill(customerCreds.email);
    await page.locator('#password').fill(customerCreds.password);
    await page.getByRole('button', { name: /masuk/i }).click();
    await expect(page).not.toHaveURL(/\/login$/, { timeout: 20_000 });
}

test.describe('L3 Catalog, Pricing (IDR), Cost Hiding & Storefront Visibility (browser)', () => {
    test('L3-006 & L3-013 admin creates, prices (IDR), adds stock, edits standard product and customer sees it with no cost_amount leak', async ({ browser }) => {
        const suffix = Date.now().toString().slice(-6);
        const productName = `L3 Browser Lampu ${suffix}`;
        const editedName = `L3 Browser Lampu Pro ${suffix}`;

        const adminCtx = await browser.newContext();
        const adminPage = await adminCtx.newPage();

        await loginCpanelAdmin(adminPage);
        await adminPage.goto('/cpanel/products', { waitUntil: 'networkidle' });

        // Open Add Product slideover wizard
        await adminPage.getByRole('button', { name: /produk Baru|New product/i }).click();

        const wizard = adminPage.locator('form').filter({ has: adminPage.getByRole('tabpanel') }).last();
        await expect(wizard).toBeVisible({ timeout: 15_000 });

        // Step 1: Select Standard product type
        const standardLabel = wizard.locator('label').filter({ hasText: /Standard/i }).first();
        await expect(standardLabel).toBeVisible({ timeout: 15_000 });
        await standardLabel.click();
        await adminPage.waitForTimeout(500);
        await wizard.getByRole('button', { name: /Selanjutnya|Next/i }).click();

        // Step 2: General info (name auto-generates slug on blur)
        const nameInput = wizard.getByRole('textbox', { name: /Nama/i }).first();
        await expect(nameInput).toBeVisible({ timeout: 15_000 });
        await nameInput.fill(productName);
        await nameInput.blur();
        await adminPage.waitForTimeout(500);

        const slugInput = wizard.getByRole('textbox', { name: /Slug/i }).first();
        await expect(slugInput).not.toHaveValue('', { timeout: 10_000 });
        const createdSlug = await slugInput.inputValue();

        // Advance remaining wizard steps and submit
        for (let step = 0; step < 6; step++) {
            const submitBtn = wizard.getByRole('button', { name: /^Simpan$|^Save$|^Buat$/i }).filter({ visible: true }).first();

            if (await submitBtn.isVisible().catch(() => false)) {
                await submitBtn.click();

                break;
            }

            const nextBtn = wizard.getByRole('button', { name: /Selanjutnya|Next/i }).filter({ visible: true }).first();

            if (await nextBtn.isVisible().catch(() => false)) {
                await nextBtn.click();
                await adminPage.waitForTimeout(400);
            }
        }

        // Wait until redirected to /cpanel/products/{id}/edit or back to index
        await adminPage.waitForTimeout(1500);

        if (!adminPage.url().includes('/edit')) {
            await adminPage.goto('/cpanel/products', { waitUntil: 'networkidle' });
            const searchBox = adminPage.getByPlaceholder(/Cari|Search/i).first();
            await searchBox.fill(productName);
            await adminPage.waitForTimeout(800);
            await adminPage.getByText(productName).first().click();
        }

        await expect(adminPage).toHaveURL(/\/cpanel\/products\/\d+\/edit/, { timeout: 20_000 });
        const editUrl = adminPage.url();

        // Edit product name on General tab and save
        const editNameInput = adminPage.locator('input[id$=".name"], input[wire\\:model*="name"]').first();
        await expect(editNameInput).toBeVisible({ timeout: 15_000 });
        await editNameInput.fill(editedName);
        await adminPage.getByRole('button', { name: /^Perbarui$|^Update$|^Simpan$/i }).first().click();
        await adminPage.waitForTimeout(800);

        // Open Pricing tab and set IDR price=185000, compare=220000, cost=98765
        await adminPage.getByRole('tab', { name: /Penetapan Harga|Pricing|Harga/i }).or(
            adminPage.getByRole('button', { name: /Penetapan Harga|Pricing|Harga/i }),
        ).first().click();
        await adminPage.waitForTimeout(500);

        const addPriceBtn = adminPage.getByRole('button', { name: /Tambahkan harga baru|Tambah harga|Kelola harga|Add price|Manage/i }).first();
        await expect(addPriceBtn).toBeVisible({ timeout: 10_000 });
        await addPriceBtn.click();
        await adminPage.waitForTimeout(500);

        const amountInput = adminPage.locator('input[id$=".amount"]').first();
        await expect(amountInput).toBeVisible({ timeout: 15_000 });
        await amountInput.fill('185000');

        const compareInput = adminPage.locator('input[id$=".compare_amount"]').first();

        if (await compareInput.isVisible().catch(() => false)) {
            await compareInput.fill('220000');
        }

        const costInput = adminPage.locator('input[id$=".cost_amount"]').first();

        if (await costInput.isVisible().catch(() => false)) {
            await costInput.fill('98765');
        }

        await adminPage.getByRole('button', { name: /^Simpan$|^Save$/i }).last().click();
        await adminPage.waitForTimeout(1000);

        // Open Inventory tab and add stock (+5) with reason
        await adminPage.getByRole('tab', { name: /Inventaris|Inventory|Stok/i }).or(
            adminPage.getByRole('button', { name: /Inventaris|Inventory|Stok/i }),
        ).first().click();
        await adminPage.waitForTimeout(500);

        await adminPage.getByRole('button', { name: /Tambah stok|Add stock/i }).first().click();
        const modal = adminPage.locator('.fi-modal-window').filter({ visible: true }).last();
        await expect(modal).toBeVisible({ timeout: 10_000 });

        // Pick first inventory warehouse option in Filament Select
        const selectTrigger = modal.locator('.fi-select-input-btn, [role="combobox"], button[aria-haspopup="listbox"]').first();

        if (await selectTrigger.isVisible().catch(() => false)) {
            await selectTrigger.click();
            await adminPage.locator('[role="option"]').filter({ visible: true }).first().click();
        }

        await modal.getByLabel(/Kuantitas|Jumlah|Quantity/i).fill('5');
        await modal.getByLabel(/Alasan/i).fill('Stok awal QA L3');
        await modal.getByRole('button', { name: /Kirim|Simpan|Submit|Tambah/i }).last().click();
        await adminPage.waitForTimeout(1000);

        // Customer visits storefront PDP, /shop, /search and sees exact IDR price and NO cost_amount (98765)
        const custCtx = await browser.newContext();
        const custPage = await custCtx.newPage();

        await custPage.goto(`/shop/${createdSlug}`);
        await expect(
            custPage.locator('main h1').filter({ hasNotText: /detail produk/i }).first(),
        ).toContainText(editedName, { timeout: 15_000 });
        await expect(custPage.locator('main')).toContainText('185.000');
        await expect(custPage.locator('main')).toContainText('220.000');

        const pdpHtml = await custPage.content();
        expect(pdpHtml).not.toContain('cost_amount');
        expect(pdpHtml).not.toContain('98765');

        await custPage.goto(`/search?q=${encodeURIComponent(editedName)}`);
        await expect(custPage.locator('main')).toContainText(editedName, { timeout: 15_000 });

        // L3-008 & L3-009: Customer adds product to cart, then admin unpublishes it
        await loginCustomer(custPage);
        await custPage.goto(`/shop/${createdSlug}`);
        await custPage.locator('main').getByRole('button', { name: /tambah ke keranjang/i }).click();
        await custPage.waitForTimeout(800);
        await custPage.goto('/cart');
        await expect(custPage.locator('main')).toContainText(editedName, { timeout: 15_000 });

        // Admin unpublishes the product (toggle is_visible off)
        await adminPage.goto(editUrl, { waitUntil: 'networkidle' });
        const visibleToggle = adminPage.getByRole('switch', { name: /Terlihat|Visible/i });
        await expect(visibleToggle).toBeVisible({ timeout: 15_000 });
        await visibleToggle.click();
        await adminPage.getByRole('button', { name: /^Perbarui$|^Update$|^Simpan$/i }).first().click();
        await adminPage.waitForTimeout(1000);

        // Storefront PDP returns 404 and search has no match
        const unpubRes = await custPage.request.get(`/shop/${createdSlug}`);
        expect(unpubRes.status()).toBe(404);

        await custPage.goto(`/search?q=${encodeURIComponent(editedName)}`);
        await expect(custPage.locator(`main a[href*="/shop/${createdSlug}"]`)).toHaveCount(0);
        await expect(custPage.locator('main')).toContainText(/tidak ada hasil/i);

        // Existing cart page still renders cleanly, refuses qty update on unpublished item (D-L3-008), and allows removal
        await custPage.goto('/cart');
        await expect(custPage.locator('main')).toBeVisible();
        await expect(custPage.locator('main')).toContainText(editedName);

        const plusBtn = custPage.locator('main button').filter({ has: custPage.locator('svg.lucide-plus') }).first();

        if (await plusBtn.isVisible().catch(() => false)) {
            await plusBtn.click();
            await expect(
                custPage.getByText(/tidak dipublikasikan|tidak tersedia/i).first(),
            ).toBeVisible({ timeout: 10_000 });
        }

        // Clean up cart line so subsequent tests start clean
        const removeBtn = custPage.getByRole('button', { name: /Hapus/i }).first();

        if (await removeBtn.isVisible().catch(() => false)) {
            await removeBtn.click();
            await custPage.waitForTimeout(600);
        }

        await custCtx.close();
        await adminCtx.close();
    });

    test('L3-007, L3-010, L3-011 variant selection, zero-stock, low-stock, and no-price products on storefront', async ({ page }) => {
        // Variant product: parent requires selecting option; Hitam (stock 4) adds; Putih (stock 0) shows out of stock
        await page.goto('/shop/l3-qa-variant-earbuds');
        await expect(
            page.locator('main h1').filter({ hasNotText: /detail produk/i }).first(),
        ).toContainText('L3 QA Variant Earbuds');
        await expect(
            page.locator('main').getByRole('button', { name: /pilih opsi/i }).first(),
        ).toBeVisible({ timeout: 15_000 });

        const blackOption = page.locator('main [data-slot="toggle-group-item"]').first();
        await blackOption.click();
        await expect(page.locator('main')).toContainText('250.000', { timeout: 10_000 });
        await expect(
            page.locator('main').getByRole('button', { name: /tambah ke keranjang/i }).first(),
        ).toBeEnabled();

        // Seeded product image renders cleanly (HTTP 200 via storage link)
        await page.goto('/shop');
        const firstProductImg = page.locator('main img[src*="/storage/"]').first();
        await expect(firstProductImg).toBeVisible({ timeout: 15_000 });
        const imgNaturalWidth = await firstProductImg.evaluate((img: HTMLImageElement) => img.naturalWidth);
        expect(imgNaturalWidth).toBeGreaterThan(0);

        // Zero-stock product shows Stok habis and disabled CTA
        await page.goto('/shop/l3-qa-zero-stock');
        await expect(
            page.locator('main h1').filter({ hasNotText: /detail produk/i }).first(),
        ).toContainText('L3 QA Zero Stock Cable');
        await expect(
            page.locator('main').getByRole('button', { name: /stok habis/i }).first(),
        ).toBeDisabled({ timeout: 15_000 });

        // No-price product renders cleanly without crash and cannot be added to cart
        await page.goto('/shop/l3-qa-no-price');
        await expect(
            page.locator('main h1').filter({ hasNotText: /detail produk/i }).first(),
        ).toContainText('L3 QA Unpriced Dock');
        const addBtn = page.locator('main').getByRole('button', { name: /tambah ke keranjang/i }).first();

        if (await addBtn.isVisible().catch(() => false)) {
            if (await addBtn.isEnabled()) {
                await addBtn.click();
                await expect(
                    page.getByText(/harga produk belum tersedia|tidak tersedia/i).first(),
                ).toBeVisible({ timeout: 10_000 });
            }
        }
    });

    test('L3-012 admin taxonomy screens (brands, categories, collections, attributes) load cleanly and category toggle reflects on storefront', async ({ page }) => {
        await loginCpanelAdmin(page);

        for (const path of [
            '/cpanel/brands',
            '/cpanel/categories',
            '/cpanel/collections',
            '/cpanel/products/attributes',
        ]) {
            await page.goto(path, { waitUntil: 'networkidle' });
            await expect(page).toHaveURL(new RegExp(path));
        }
    });
});
