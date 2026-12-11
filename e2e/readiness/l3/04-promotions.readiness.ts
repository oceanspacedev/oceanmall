import { expect, test } from '@playwright/test';
import type { APIRequestContext, Page } from '@playwright/test';

import { addApiCart, addWebCart, apiData, customerLogin, fixture, inertiaProps } from './support';

async function webCoupon(page: Page, code: string, expected: number, error?: RegExp): Promise<void> {
    await page.getByPlaceholder('Masukkan kode').fill(code);
    await page.getByRole('button', { name: 'Terapkan', exact: true }).click();

    if (error) {
        await expect(page.getByText(error).first()).toBeVisible();
    } else {
        await expect(page.getByText(code.toUpperCase(), { exact: true }).first()).toBeVisible();
    }

    const props = await inertiaProps(page, '/cart');
    expect(props.cartContext.discountTotal).toBe(expected);

    if (expected > 0) {
        await page.getByRole('button', { name: 'Hapus', exact: true }).filter({ visible: true }).last().click();
        await expect(page.getByPlaceholder('Masukkan kode')).toBeVisible();
    }
}

async function apiCoupon(api: APIRequestContext, code: string, expected: number): Promise<void> {
    const response = await api.post('/api/v1/cart/coupon', { data: { code } });

    if (expected === 0) {
        expect(response.status()).toBe(422);
        expect((await response.json()).message).toMatch(/Kupon/i);
        expect((await apiData(await api.get('/api/v1/cart'))).totals.discount).toBe(0);
    } else {
        expect((await apiData(response)).totals.discount).toBe(expected);
        await apiData(await api.delete('/api/v1/cart/coupon'));
    }
}

test('L3-020 product scope and customer eligibility agree on web and API', async ({ browser, playwright, baseURL }) => {
    const { customer, other, product, extra, codes } = fixture('promotions');

    for (const [actor, eligible] of [[customer, true], [other, false]]) {
        fixture('clear-coupon-limit', actor.id);
        const context = await browser.newContext({ baseURL });
        const page = await context.newPage();
        const api = await playwright.request.newContext({ baseURL, extraHTTPHeaders: { Authorization: `Bearer ${actor.token}`, Accept: 'application/json' } });

        try {
            await customerLogin(page, actor.email);
            await addWebCart(page, extra);
            await webCoupon(page, codes.product, 0, /Kupon (tidak dapat digunakan|tidak valid)/i);
            await apiCoupon(api, codes.product, 0);
            await addWebCart(page, product);
            await webCoupon(page, codes.product, 30000);
            await apiCoupon(api, codes.product, 30000);
            await webCoupon(page, codes.customer, eligible ? 60000 : 0, eligible ? undefined : /Kupon (tidak dapat digunakan|tidak valid)/i);
        } finally {
            await api.dispose();
            await context.close();
        }
    }

    for (const [actor, expected] of [[customer, 60000], [other, 0]]) {
        fixture('clear-coupon-limit', actor.id);
        const api = await playwright.request.newContext({ baseURL, extraHTTPHeaders: { Authorization: `Bearer ${actor.token}`, Accept: 'application/json' } });

        try {
            await apiCoupon(api, codes.customer, expected);
        } finally {
            await api.dispose();
        }
    }
});

test('L3-021 amount and quantity checks accept the exact thresholds on web and API', async ({ page, playwright, baseURL }) => {
    const { customer, other, product, codes } = fixture('promotions');
    fixture('clear-coupon-limit', customer.id);
    fixture('clear-coupon-limit', other.id);
    const api = await playwright.request.newContext({ baseURL, extraHTTPHeaders: { Authorization: `Bearer ${other.token}`, Accept: 'application/json' } });

    try {
        await customerLogin(page, customer.email);
        await addWebCart(page, product);
        await webCoupon(page, codes.amount, 0, /Kupon (tidak dapat digunakan|tidak valid)/i);
        await webCoupon(page, codes.quantity, 0, /Kupon (tidak dapat digunakan|tidak valid)/i);
        await addWebCart(page, product);
        await addWebCart(page, product);
        await webCoupon(page, codes.amount, 90000);
        await webCoupon(page, codes.quantity, 90000);

        await addApiCart(api, product.id, 2);
        await apiCoupon(api, codes.amount, 0);
        await apiCoupon(api, codes.quantity, 0);
        await addApiCart(api, product.id, 3);
        await apiCoupon(api, codes.amount, 90000);
        await apiCoupon(api, codes.quantity, 90000);
    } finally {
        await api.dispose();
    }
});

test('L3-022 unavailable codes keep checkout free of coupon discounts', async ({ browser, playwright, baseURL }) => {
    const { customer, other, product, codes } = fixture('promotions');
    const cases = [
        { emailActor: customer, codes: [codes.perUser, codes.disabled, codes.expired] },
        { emailActor: other, codes: [`MISSING-${Date.now()}`, codes.future, codes.global] },
    ];

    for (const { emailActor, codes: unavailableCodes } of cases) {
        const context = await browser.newContext({ baseURL });
        const page = await context.newPage();
        const api = await playwright.request.newContext({ baseURL, extraHTTPHeaders: { Authorization: `Bearer ${emailActor.token}`, Accept: 'application/json' } });

        try {
            fixture('clear-coupon-limit', emailActor.id);
            await customerLogin(page, emailActor.email);
            await addWebCart(page, product);

            for (const unavailable of unavailableCodes) {
                await webCoupon(page, unavailable, 0, /Kode kupon tidak valid|Kuota kupon sudah habis|hanya dapat digunakan satu kali/i);
            }

            expect((await inertiaProps(page, '/checkout')).cartContext.discountTotal).toBe(0);
            await api.dispose();
        } finally {
            await context.close();
        }
    }

    const { customer: apiCustomer, other: apiOther, product: apiProduct, codes: apiCodes } = fixture('promotions');

    for (const [actor, unavailableCodes] of [[apiCustomer, [apiCodes.perUser, apiCodes.disabled, apiCodes.expired]], [apiOther, [`MISSING-${Date.now()}`, apiCodes.future, apiCodes.global]]]) {
        fixture('clear-coupon-limit', actor.id);
        const api = await playwright.request.newContext({ baseURL, extraHTTPHeaders: { Authorization: `Bearer ${actor.token}`, Accept: 'application/json' } });

        try {
            await addApiCart(api, apiProduct.id);

            for (const unavailable of unavailableCodes) {
                await apiCoupon(api, unavailable, 0);
            }

            expect((await apiData(await api.get('/api/v1/checkout'))).cart.totals.discount).toBe(0);
        } finally {
            await api.dispose();
        }
    }
});
