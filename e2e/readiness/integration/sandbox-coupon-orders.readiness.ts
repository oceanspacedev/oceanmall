import { execFileSync } from 'node:child_process';
import { appendFileSync } from 'node:fs';
import path from 'node:path';
import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
import { addToCart, artisan, checkoutSummary, chooseRate, fillNewAddress, jakartaAddress, loginCpanel, registerCustomer, root, rupiah } from '../l1/helpers';

/**
 * Integration candidate: one prepaid and one COD order, each with OCEAN10, booked on the
 * Komerce sandbox. Komerce's own record of each booking is read back and compared with
 * the checkout total (docs/production-readiness/integration/tools/komerce-booking.php).
 *
 *   QA_BASE_URL=http://127.0.0.1:8180 npx playwright test -c e2e/readiness/playwright.config.ts integration
 */

test.describe.configure({ mode: 'serial' });

const PRODUCT = 'minimo-kabel-data-4-in-1-240w-crossbody-lanyard-dsf04';
const evidence = path.join(root, 'docs/production-readiness/integration/sandbox-orders.txt');

type Booking = {
    order: string;
    checkout_total: number;
    order_lines: number;
    shipping: number;
    komerce_grand_total: number;
    komerce_cod_value: number;
    grand_total_equals_checkout_total: boolean;
    shipments: Array<{ komerce: Record<string, unknown>; fulfillment_error: string | null }>;
};

function booking(number: string): Booking {
    return JSON.parse(execFileSync('php', ['docs/production-readiness/integration/tools/komerce-booking.php', number], {
        cwd: root,
        encoding: 'utf8',
        timeout: 120_000,
    })) as Booking;
}

function record(...lines: string[]): void {
    appendFileSync(evidence, `${lines.join('\n')}\n`);
}

/** A new customer buys two units with OCEAN10, J&T EZ to Jakarta, and pays with `method`. */
async function couponedOrder(page: Page, tag: string, method: RegExp): Promise<{ number: string; id: string; summary: Record<string, string> }> {
    const customer = await registerCustomer(page, tag);
    await addToCart(page, PRODUCT, { quantity: 2 });

    await page.goto('/cart');
    await page.getByLabel('Kode kupon').fill('OCEAN10');
    await page.getByRole('button', { name: 'Terapkan' }).click();
    await expect(page.locator('main').getByText(/OCEAN10/).first()).toBeVisible();

    await page.goto('/checkout');
    await fillNewAddress(page, jakartaAddress);
    await chooseRate(page, 'J&T Express - EZ');
    const summary = await checkoutSummary(page);

    await page.locator('main').getByText(method).first().click();
    await page.getByRole('button', { name: /bayar sekarang|buat pesanan/i }).click();
    await expect(page).toHaveURL(/\/checkout\/success\//, { timeout: 90_000 });
    const number = (/ORD-\d{8}-\d{6}/.exec(await page.locator('main').innerText()) ?? [''])[0];
    expect(number).not.toBe('');
    const id = new URL(page.url()).pathname.split('/').at(-1) ?? '';

    record(`--- ${number} (${customer.email}) ---`, `checkout summary: ${JSON.stringify(summary)}`);

    return { number, id, summary };
}

test('prepaid BCA VA order with OCEAN10 is paid and booked on the sandbox', async ({ page }) => {
    test.setTimeout(420_000);
    const { number, summary } = await couponedOrder(page, 'cand-prepaid', /^BCA Virtual Account$/);

    const paid = artisan('komerce:simulate-payment', number);
    record(`$ php artisan komerce:simulate-payment ${number}`, paid.trim());
    expect(paid).toContain('payment=paid');

    await expect.poll(() => booking(number).shipments[0]?.komerce.order_no ?? null, { timeout: 240_000, intervals: [5_000] }).toBeTruthy();
    const booked = booking(number);
    record(`$ php docs/production-readiness/integration/tools/komerce-booking.php ${number}`, JSON.stringify(booked, null, 2));

    expect(booked.checkout_total).toBe(rupiah(summary['Total termasuk pajak']));
    expect(booked.komerce_cod_value).toBe(0);
    // D-L1-003: Komerce checks a prepaid booking against the declared lines plus shipping.
    expect(booked.komerce_grand_total).toBe(booked.order_lines + booked.shipping);
});

test('COD order with OCEAN10 is booked on the sandbox for the checkout total', async ({ page, browser }) => {
    test.setTimeout(420_000);
    const { number, id, summary } = await couponedOrder(page, 'cand-cod', /Bayar di tempat \(COD\)/i);

    const staff = await browser.newPage();

    try {
        await loginCpanel(staff);
        await staff.goto(`/cpanel/orders/${id}/detail`);
        await staff.getByRole('button', { name: /Daftarkan & Pickup Komerce|Request Pickup Komerce/i }).first().click();
        await expect.poll(() => booking(number).shipments[0]?.komerce.order_no ?? null, { timeout: 180_000, intervals: [5_000] }).toBeTruthy();
    } finally {
        await staff.close();
    }

    const booked = booking(number);
    record(`$ php docs/production-readiness/integration/tools/komerce-booking.php ${number}`, JSON.stringify(booked, null, 2));

    expect(booked.checkout_total).toBe(rupiah(summary['Total termasuk pajak']));
    expect(booked.shipments[0].komerce.payment_method).toBe('COD');
    expect(booked.komerce_cod_value).toBe(booked.checkout_total);
    expect(booked.komerce_grand_total).toBe(booked.checkout_total);
});
