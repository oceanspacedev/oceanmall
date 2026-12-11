import { execFileSync, spawnSync } from 'node:child_process';
import { createHmac } from 'node:crypto';
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect } from '@playwright/test';
import type { Page } from '@playwright/test';

/** Lane L1 helpers: sign-in, checkout steps and the server-side probe. */

export const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../..');
export const evidenceDir = path.join(root, 'docs/production-readiness/lanes/l1/evidence');

export const admin = { email: 'admin@oceanmall.test', password: 'password123' };

/** Runs a lane tool (php) in the worktree and returns its stdout. */
export function php(script: string, ...args: string[]): string {
    return execFileSync('php', [path.join(root, 'docs/production-readiness/lanes/l1/tools', script), ...args], {
        cwd: root,
        encoding: 'utf8',
        timeout: 180_000,
    });
}

/** Runs an artisan command in the worktree and returns its output. */
export function artisan(...args: string[]): string {
    return execFileSync('php', ['artisan', ...args], { cwd: root, encoding: 'utf8', timeout: 300_000 });
}

/** Runs an artisan command that may exit non-zero on purpose; returns its exit code and output. */
export function artisanResult(...args: string[]): { code: number; output: string } {
    const run = spawnSync('php', ['artisan', ...args], { cwd: root, encoding: 'utf8', timeout: 300_000 });

    return { code: run.status ?? -1, output: `${run.stdout}${run.stderr}` };
}

/** Saves text evidence under the lane evidence folder. */
export function saveEvidence(name: string, content: string): string {
    mkdirSync(evidenceDir, { recursive: true });
    const file = path.join(evidenceDir, name);
    writeFileSync(file, content);

    return file;
}

export async function screenshot(page: Page, name: string): Promise<void> {
    mkdirSync(path.join(evidenceDir, 'screens'), { recursive: true });
    await page.screenshot({ path: path.join(evidenceDir, 'screens', `${name}.png`), fullPage: true });
}

export async function loginCpanel(page: Page): Promise<void> {
    await page.goto('/cpanel/login');
    await page.locator('#form\\.email').fill(admin.email);
    await page.locator('#form\\.password').fill(admin.password);
    await page.locator('button[type="submit"]').click();
    await expect(page).toHaveURL(/\/cpanel\/(dashboard|$)/, { timeout: 30_000 });
}

export async function loginCustomer(page: Page, email: string, password: string): Promise<void> {
    await page.goto('/login');
    await page.locator('#email').fill(email);
    await page.locator('#password').fill(password);
    await page.getByRole('button', { name: /masuk/i }).click();
    await expect(page).not.toHaveURL(/\/login/, { timeout: 20_000 });
}

/** Last verification link mailed to an address (MAIL_MAILER=log writes mail to laravel.log). */
export function verificationLink(email: string): string {
    const log = readFileSync(path.join(root, 'storage/logs/laravel.log'), 'utf8');
    const start = log.lastIndexOf(`To: ${email}`);
    expect(start, `no mail to ${email} in laravel.log`).toBeGreaterThan(-1);
    const match = /Verifikasi Alamat Surel: (\S+)/.exec(log.slice(start));
    expect(match, `no verification link for ${email}`).not.toBeNull();

    return (match as RegExpExecArray)[1];
}

/** Registers a new customer through /register and verifies the address from the logged mail. */
export async function registerCustomer(page: Page, tag: string): Promise<{ email: string; password: string }> {
    const email = `l1-${tag}-${Date.now()}@mailinator.com`;
    const password = customerPassword;
    await page.goto('/register');
    await page.locator('#first_name').fill('Pembeli');
    await page.locator('#last_name').fill(`L1 ${tag}`);
    await page.locator('#email').fill(email);
    await page.locator('#password').fill(password);
    await page.locator('#password_confirmation').fill(password);
    await page.getByRole('button', { name: /daftar/i }).click();
    await expect(page).toHaveURL(/\/email\/verify/, { timeout: 30_000 });

    let link = '';
    await expect.poll(() => {
        try {
            link = verificationLink(email);
        } catch {
            return '';
        }

        return link;
    }, { timeout: 30_000 }).not.toBe('');
    await page.goto(link);
    await expect(page).not.toHaveURL(/\/email\/verify$/);

    return { email, password };
}

/** Which order and customer each story used, shared between specs (Playwright wipes test-results). */
const stateFile = path.join(evidenceDir, 'run-state.json');

/** Every customer this lane registers uses this password. */
export const customerPassword = 'Rahasia-L1-2026';

export function readState(): Record<string, string> {
    try {
        return JSON.parse(readFileSync(stateFile, 'utf8')) as Record<string, string>;
    } catch {
        return {};
    }
}

export function writeState(patch: Record<string, string>): void {
    mkdirSync(path.dirname(stateFile), { recursive: true });
    writeFileSync(stateFile, JSON.stringify({ ...readState(), ...patch }, null, 2));
}

/** Adds a product from its page; a variant product picks `variant` first. */
export async function addToCart(page: Page, slug: string, options: { variant?: string; quantity?: number } = {}): Promise<void> {
    await page.goto(`/shop/${slug}`);

    if (options.variant) {
        await page.locator('main').getByRole('button', { name: options.variant, exact: true }).click();
    }

    if (options.quantity && options.quantity > 1) {
        await page.locator('main').getByRole('spinbutton', { name: 'Jumlah' }).first().fill(String(options.quantity));
    }

    const add = page.locator('main').getByRole('button', { name: /tambah ke keranjang/i }).first();
    await expect(add).toBeEnabled();
    const saved = page.waitForResponse((r) => r.url().endsWith('/cart') && r.request().method() === 'POST');
    await add.click();
    expect((await saved).status()).toBeLessThan(400);
}

/** Fills a new address on the checkout address step and picks the destination from the search. */
export async function fillNewAddress(page: Page, address: { first: string; last: string; street: string; phone: string; search: string; pick: RegExp }): Promise<void> {
    const other = page.getByRole('button', { name: /pakai alamat lain/i });

    if (await other.isVisible().catch(() => false)) {
        await other.click();
    }

    await page.getByLabel('Nama depan').fill(address.first);
    await page.getByLabel('Nama belakang').fill(address.last);
    await page.getByLabel('Alamat', { exact: true }).fill(address.street);
    await page.getByLabel('Nomor telepon').fill(address.phone);
    await page.getByRole('searchbox', { name: /kecamatan pengiriman/i }).fill(address.search);
    await page.getByRole('button', { name: address.pick }).first().click();
    await page.getByRole('button', { name: /lanjut ke pengiriman/i }).click();
    await expect(page.getByRole('heading', { name: /metode pengiriman/i })).toBeVisible({ timeout: 60_000 });
}

/** Picks a courier service by its visible name and moves to the payment step. */
export async function chooseRate(page: Page, service: string): Promise<string> {
    await expect(page.getByRole('heading', { name: /metode pengiriman/i })).toBeVisible({ timeout: 60_000 });
    const option = page.getByText(service, { exact: true }).first();
    await expect(option).toBeVisible({ timeout: 60_000 });
    await option.click();
    await page.getByRole('button', { name: /lanjut ke pembayaran/i }).click();
    await expect(page.getByRole('heading', { name: /metode pembayaran/i })).toBeVisible({ timeout: 30_000 });
    // The summary shows the picked delivery price once the page has re-rendered.
    await expect(page.locator('main dt', { hasText: 'Ongkir' }).locator('xpath=following-sibling::dd[1]')).toHaveText(/Rp/, { timeout: 30_000 });

    return service;
}

/** Reads the order summary money lines shown on the checkout page. */
export async function checkoutSummary(page: Page): Promise<Record<string, string>> {
    const summary: Record<string, string> = {};
    const terms = page.locator('main dt');
    const count = await terms.count();

    for (let i = 0; i < count; i++) {
        const term = (await terms.nth(i).innerText()).trim();
        summary[term] = (await page.locator('main dd').nth(i).innerText()).trim();
    }

    return summary;
}

/** Picks a payment method and places the order; returns the order number from the success page. */
export async function payWith(page: Page, method: string): Promise<string> {
    await page.getByText(method, { exact: true }).first().click();
    await page.getByRole('button', { name: /bayar sekarang|buat pesanan/i }).click();
    await expect(page).toHaveURL(/\/checkout\/success\/|\/account\/orders\//, { timeout: 90_000 });
    const number = /ORD-\d{8}-\d{6}/.exec(await page.locator('main').innerText());
    expect(number, 'order number on the page').not.toBeNull();

    return (number as RegExpExecArray)[0];
}

/** Rupiah text ("Rp 115.000") to an integer. */
export function rupiah(text: string): number {
    const digits = text.replace(/[^\d-]/g, '');

    return Number.parseInt(digits, 10);
}

/** Runs the probe for one order and returns its JSON. */
export function probe(number: string): Probe {
    return JSON.parse(php('probe.php', number)) as Probe;
}

export type Probe = {
    order: Record<string, unknown> & { id: number; number: string; status: string; payment_status: string; shipping_status: string; price_amount: number };
    money_check: { items_subtotal: number; items_discount: number; shipments_cost: number; expected_price_amount: number; price_amount: number; matches: boolean };
    items: Array<Record<string, unknown> & { sku: string; quantity: number; unit_price: number; stock_now: number }>;
    payment_transactions: Array<Record<string, unknown>>;
    shipments: Array<Record<string, unknown> & { metadata: Record<string, unknown> | null }>;
    discount: Record<string, unknown> | null;
    discount_redemptions: Array<Record<string, unknown>>;
    customer_notifications: Array<{ kind: string | null; title: string | null }>;
    mail: Array<{ subject: string; to: string }>;
    refunds: Array<Record<string, unknown>>;
    shopper_order_shipping: Array<Record<string, unknown>>;
    notes: Array<Record<string, unknown>>;
};

export const jakartaAddress = {
    first: 'Pembeli',
    last: 'Lane L1',
    street: 'Jl. Senopati No. 10',
    phone: '081234567890',
    search: 'Kebayoran Baru',
    pick: /^GUNUNG, KEBAYORAN BARU/,
};

/** Cart, optional coupon, checkout with the saved (or a new Jakarta) address, J&T EZ, then pays. */
export async function placeOrder(
    page: Page,
    order: { items: Array<{ slug: string; variant?: string; quantity?: number }>; coupon?: string; method: string },
): Promise<string> {
    for (const item of order.items) {
        await addToCart(page, item.slug, item);
    }

    if (order.coupon) {
        await page.goto('/cart');
        await page.getByLabel('Kode kupon').fill(order.coupon);
        await page.getByRole('button', { name: 'Terapkan' }).click();
        await expect(page.locator('main').getByText(order.coupon).first()).toBeVisible();
    }

    await page.goto('/checkout');
    const rates = page.getByRole('heading', { name: /metode pengiriman/i });
    const addressForm = page.getByRole('searchbox', { name: /kecamatan pengiriman/i });
    await expect(rates.or(addressForm)).toBeVisible({ timeout: 60_000 });

    if (await addressForm.isVisible()) {
        await fillNewAddress(page, jakartaAddress);
    }

    await chooseRate(page, 'J&T Express - EZ');

    return payWith(page, order.method);
}

/** Reads one key of the worktree .env without printing it. */
function envValue(key: string): string {
    const line = readFileSync(path.join(root, '.env'), 'utf8').split('\n').find((l) => l.startsWith(`${key}=`)) ?? '';

    return line.slice(key.length + 1).trim().replace(/^"|"$/g, '');
}

/** A Komerce payment callback signed with the .env secret (HMAC-SHA256 of the raw body), or with `signature`. */
export async function paymentWebhook(page: Page, body: Record<string, unknown>, signature?: string): Promise<{ status: number; text: string }> {
    const raw = JSON.stringify(body);
    const signed = signature ?? createHmac('sha256', envValue('KOMERCE_WEBHOOK_SECRET')).update(raw).digest('hex');
    const response = await page.request.post('/webhooks/komerce/payment', {
        data: raw,
        headers: { 'Content-Type': 'application/json', 'X-Callback-Api-Key': signed },
    });

    return { status: response.status(), text: await response.text() };
}

export function stock(...args: string[]): { stock: Record<string, number>; coupon: { total_use: number } | null } {
    return JSON.parse(php('stock.php', ...args)) as { stock: Record<string, number>; coupon: { total_use: number } | null };
}
