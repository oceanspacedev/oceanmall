import { expect, test } from '@playwright/test';
import {
    addToCart,
    artisan,
    checkoutSummary,
    chooseRate,
    fillNewAddress,
    payWith,
    php,
    probe,
    registerCustomer,
    readState,
    rupiah,
    saveEvidence,
    screenshot,
    writeState,
} from './helpers';

test.describe.configure({ mode: 'serial' });

const SIMPLE = { slug: 'minimo-kabel-data-4-in-1-240w-crossbody-lanyard-dsf04', sku: 'MINIMO-DSF04', price: 104_000 };
const VARIANT = {
    slug: 'minimo-kabel-data-4-in-1-240w-spiral-fragrance-edition',
    variant: 'Charger 20W + Cable 4 in 1',
    sku: 'MINIMO-KABEL-DATA-4-02',
    price: 198_000,
};

/**
 * L1-004 register, L1-005 search + variant cart + OCEAN10, L1-006 new address + destination
 * search + Delivery quote, L1-007 BCA virtual account order with its instructions page.
 * Money is checked by hand: 2 x 104.000 + 198.000 = 406.000, OCEAN10 = 40.600.
 */
test('L1-004..007 a new customer orders a multi-item variant cart with OCEAN10 and pays by BCA VA', async ({ page }) => {
    test.setTimeout(300_000);
    const before = JSON.parse(php('stock.php', SIMPLE.sku, VARIANT.sku, '--coupon=OCEAN10')) as { stock: Record<string, number>; coupon: { total_use: number } };

    const customer = await registerCustomer(page, 'va');

    // Browse and search.
    await page.getByRole('searchbox', { name: 'Cari produk' }).fill('Crossbody Lanyard');
    await page.getByRole('searchbox', { name: 'Cari produk' }).press('Enter');
    await expect(page).toHaveURL(/\/search\?q=/);
    const hit = page.locator(`main a[href*="/shop/${SIMPLE.slug}"]`).first();
    await expect(hit).toBeVisible();
    await screenshot(page, 'L1-005-search');

    await addToCart(page, SIMPLE.slug, { quantity: 2 });
    await addToCart(page, VARIANT.slug, { variant: VARIANT.variant });

    await page.goto('/cart');
    await page.getByLabel('Kode kupon').fill('OCEAN10');
    await page.getByRole('button', { name: 'Terapkan' }).click();
    await expect(page.locator('main').getByText(/OCEAN10/).first()).toBeVisible();
    await screenshot(page, 'L1-005-cart-coupon');
    const cartText = await page.locator('main').innerText();

    await page.goto('/checkout');
    await fillNewAddress(page, {
        first: 'Pembeli',
        last: 'Satu',
        street: 'Jl. Senopati No. 10',
        phone: '081234567890',
        search: 'Kebayoran Baru',
        pick: /^GUNUNG, KEBAYORAN BARU/,
    });
    await screenshot(page, 'L1-006-rates');
    const rate = await chooseRate(page, 'J&T Express - EZ');
    const summary = await checkoutSummary(page);
    await screenshot(page, 'L1-006-payment-step');

    const number = await payWith(page, 'BCA Virtual Account');
    await screenshot(page, 'L1-007-instructions');
    const successText = await page.locator('main').innerText();
    writeState({ vaOrder: number, vaCustomer: customer.email });

    const shipping = rupiah(summary.Ongkir);
    const expectedSubtotal = 2 * SIMPLE.price + VARIANT.price;
    const expectedDiscount = Math.round(expectedSubtotal * 0.1);
    const expectedTotal = expectedSubtotal - expectedDiscount + shipping;
    const state = probe(number);
    const after = JSON.parse(php('stock.php', SIMPLE.sku, VARIANT.sku, '--coupon=OCEAN10')) as { stock: Record<string, number>; coupon: { total_use: number } };

    saveEvidence('L1-007-va-order.txt', [
        `customer: ${customer.email}`,
        `rate chosen: ${rate}`,
        `checkout summary: ${JSON.stringify(summary)}`,
        `hand-computed: subtotal ${expectedSubtotal}, OCEAN10 ${expectedDiscount}, shipping ${shipping}, total ${expectedTotal}`,
        `stock before: ${JSON.stringify(before)}`,
        `stock after:  ${JSON.stringify(after)}`,
        '--- cart page ---',
        cartText,
        '--- success page ---',
        successText,
        '--- probe ---',
        JSON.stringify(state, null, 2),
    ].join('\n'));

    expect(rupiah(summary['Total termasuk pajak'])).toBe(expectedTotal);
    expect(successText).toContain(new Intl.NumberFormat('id-ID').format(expectedTotal));
    expect(successText).toMatch(/BCA/);
    expect(state.order.price_amount).toBe(expectedTotal);
    expect(state.money_check.matches).toBe(true);
    expect(state.money_check.items_discount).toBe(expectedDiscount);
    expect(state.order.payment_status).toBe('pending');
    expect(after.stock[SIMPLE.sku]).toBe(before.stock[SIMPLE.sku] - 2);
    expect(after.stock[VARIANT.sku]).toBe(before.stock[VARIANT.sku] - 1);
    expect(after.coupon.total_use).toBe(before.coupon.total_use + 1);
    expect(state.payment_transactions.length).toBeGreaterThan(0);
});

/**
 * L1-008 payment received (simulate-payment: the real paid path, provider status stubbed PAID)
 * and L1-009 the paid couponed order is booked with Komerce Delivery without any manual retry.
 */
test('L1-008/009 the payment is received and the couponed order is booked automatically', async () => {
    test.setTimeout(180_000);
    const number = readState().vaOrder;
    const paid = artisan('komerce:simulate-payment', number);
    await expect.poll(() => probe(number).shipments[0]?.awb ?? null, { timeout: 120_000, intervals: [3_000] }).toBeTruthy();
    const booked = probe(number);
    const komerce = (booked.shipments[0].metadata?.komerce ?? {}) as Record<string, unknown>;

    saveEvidence('L1-009-automatic-booking.txt', [
        `$ php artisan komerce:simulate-payment ${number}`,
        paid,
        JSON.stringify({ order: booked.order, shipments: booked.shipments, notifications: booked.customer_notifications, mail: booked.mail }, null, 2),
    ].join('\n'));

    expect(paid).toContain('payment=paid');
    expect(booked.order.invoice_number).toBeTruthy();
    expect(String(komerce.order_no)).toMatch(/^KOM/);
    expect(komerce.fulfillment_error).toBeUndefined();
    expect(booked.customer_notifications.map((n) => n.kind)).toEqual(expect.arrayContaining(['awaiting_payment', 'paid', 'shipped']));
});
