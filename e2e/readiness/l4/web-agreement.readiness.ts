import { readFileSync, writeFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';
import type { Locator, Page } from '@playwright/test';
import {
    gotoFirstProduct,
    selectFirstAvailableVariantIfNeeded,
} from '../../helpers/qa';

/**
 * L4: the Web side of the Android journeys. Each test checks that what the app did lands on the
 * Web for the same account (or does something on the Web that the app must then show).
 * The account and the ids come from the environment, because the Android steps make them:
 *
 *   QA_BASE_URL=http://127.0.0.1:8140 L4_EMAIL=... L4_PASSWORD=... \
 *     npx playwright test -c e2e/readiness/playwright.config.ts l4 -g "<test title>"
 */

const here = dirname(fileURLToPath(import.meta.url));
const evidence = resolve(
    here,
    '../../../docs/production-readiness/lanes/l4/evidence/web',
);

function env(name: string): string {
    const value = process.env[name];

    if (!value) {
        throw new Error(`${name} is required for this L4 step`);
    }

    return value;
}

async function signIn(
    page: Page,
    email: string,
    password: string,
): Promise<void> {
    await page.goto('/login');
    await page.getByLabel('Email').fill(email);
    await page.locator('#password').fill(password);
    await page.getByRole('button', { name: /masuk/i }).click();
    await expect(page).not.toHaveURL(/\/login$/, { timeout: 20_000 });
}

/** Checkout courier radios are visually hidden; click the card label like a customer does. */
async function chooseRate(radio: Locator): Promise<void> {
    const label = radio.locator('xpath=ancestor::label[1]');

    if (await label.count()) {
        await label.first().click();

        return;
    }

    await radio.check({ force: true });
}

/** The newest verification link the log mailer wrote for this user id. */
function latestVerificationLink(userId: string): string {
    const log = readFileSync(
        resolve(here, '../../../storage/logs/laravel.log'),
        'utf8',
    );
    const links = [
        ...log.matchAll(
            /https?:\/\/[^\s"<>]+\/email\/verify\/(\d+)\/[^\s"<>]+/g,
        ),
    ]
        .filter((match) => match[1] === userId)
        .map((match) => match[0].replaceAll('&amp;', '&'));

    if (links.length === 0) {
        throw new Error(
            `no verification link for user ${userId} in storage/logs/laravel.log`,
        );
    }

    return links[links.length - 1];
}

test.describe('L4 Web agreement', () => {
    test('L4-004 app-registered account verifies its email and signs in on the Web', async ({
        page,
    }) => {
        await page.goto(latestVerificationLink(env('L4_USER_ID')));
        await page.screenshot({
            path: `${evidence}/l4-004-verify-link.png`,
            fullPage: true,
        });

        await signIn(page, env('L4_EMAIL'), env('L4_PASSWORD'));
        await page.goto('/account/orders');
        // `verified` middleware: an unverified account is sent to the verification notice.
        await expect(page).toHaveURL(/\/account\/orders/);
        await page.screenshot({
            path: `${evidence}/l4-004-web-account.png`,
            fullPage: true,
        });
    });

    test('L4-012 an order placed in the app shows on the Web with the same total and status', async ({
        page,
    }) => {
        const number = env('L4_ORDER');
        const total = env('L4_TOTAL');
        await signIn(page, env('L4_EMAIL'), env('L4_PASSWORD'));
        await page.goto('/account/orders');
        await expect(page.getByText(number).first()).toBeVisible();
        await page.screenshot({
            path: `${evidence}/l4-012-${number}-list.png`,
            fullPage: true,
        });
        // The card's "Detail" link points at /account/orders/{id}.
        await page.goto(`/account/orders/${env('L4_ORDER_ID')}`);
        await expect(page.getByText(number).first()).toBeVisible();
        await expect(
            page.getByText(new RegExp(total.replace('.', '\\.'))).first(),
        ).toBeVisible();

        if (process.env.L4_STATUS) {
            await expect(
                page.getByText(new RegExp(process.env.L4_STATUS, 'i')).first(),
            ).toBeVisible();
        }

        await page.screenshot({
            path: `${evidence}/l4-012-${number}-detail.png`,
            fullPage: true,
        });
    });

    test('L4-016 the app address is on the Web and a Web address is saved for the app', async ({
        page,
    }) => {
        const appStreet =
            process.env.L4_APP_ADDRESS_STREET ??
            'Jl. Senopati No. 10 RT 01/RW 02';
        const webStreet =
            process.env.L4_WEB_ADDRESS_STREET ?? 'Jl. Web Agreement L4 No. 2';

        await signIn(page, env('L4_EMAIL'), env('L4_PASSWORD'));
        await page.goto('/account/addresses');
        await expect(page.getByText(appStreet).first()).toBeVisible();

        if ((await page.getByText(webStreet).count()) === 0) {
            await page.getByRole('button', { name: 'Tambah' }).click();
            await page.locator('#first_name').fill('Rani');
            await page.locator('#last_name').fill('Web');
            await page.locator('#street_address').fill(webStreet);
            await page.locator('#phone_number').fill('081234567802');
            await page.locator('#destination_query').fill('Kebayoran Baru');
            const destination = page
                .locator('li', { hasText: /Kebayoran Baru/i })
                .first();
            await expect(destination).toBeVisible({ timeout: 20_000 });
            await destination.click();
            await page.locator('#country_id').click();
            await page.getByRole('option', { name: 'Indonesia' }).click();
            await page.getByRole('button', { name: 'Simpan' }).click();
            await expect(page.getByText(webStreet).first()).toBeVisible({
                timeout: 20_000,
            });
        }

        await page.screenshot({
            path: `${evidence}/l4-016-web-addresses.png`,
            fullPage: true,
        });
        writeFileSync(
            `${evidence}/l4-016-addresses.txt`,
            [
                `app address visible on web: ${appStreet}`,
                `web address visible on web: ${webStreet}`,
                'The Android side must show the Web address in Daftar alamat; pair this file with the app screenshot/db row.',
                '',
            ].join('\n'),
        );
    });

    test('L4-017/L4-018 the shared cart is visible on the Web and a Web order is placed', async ({
        page,
    }) => {
        test.setTimeout(180_000);
        const appItem =
            process.env.L4_APP_CART_ITEM ??
            'Minimo Kabel Data 4 in 1 240W Spiral Fragrance Edition';

        await signIn(page, env('L4_EMAIL'), env('L4_PASSWORD'));
        await page.goto('/cart');
        await expect(page.getByText(appItem).first()).toBeVisible({
            timeout: 20_000,
        });
        await page.screenshot({
            path: `${evidence}/l4-017-web-cart-app-line.png`,
            fullPage: true,
        });

        await gotoFirstProduct(page);
        await selectFirstAvailableVariantIfNeeded(page);
        const productName = (
            (await page
                .locator('main h1')
                .filter({ hasNotText: 'Detail produk' })
                .first()
                .textContent()) ?? ''
        ).trim();
        const addButton = page
            .locator('main')
            .getByRole('button', {
                name: /tambah ke keranjang/i,
            })
            .first();
        await expect(addButton).toBeEnabled({ timeout: 15_000 });
        await addButton.click();
        await page.waitForTimeout(1_000);

        await page.goto('/cart');
        await expect(page.getByText(appItem).first()).toBeVisible({
            timeout: 20_000,
        });

        if (productName !== '') {
            await expect(page.getByText(productName).first()).toBeVisible({
                timeout: 20_000,
            });
        }

        await page.screenshot({
            path: `${evidence}/l4-017-web-cart-shared-lines.png`,
            fullPage: true,
        });
        writeFileSync(
            `${evidence}/l4-017-cart-agreement.txt`,
            [
                `app line visible in web cart: ${appItem}`,
                `web-added line visible in web cart: ${productName}`,
                'Pair with the Android cart screenshot/db rows for the same signed-in account.',
                '',
            ].join('\n'),
        );

        await page.goto('/checkout');
        await page.waitForLoadState('networkidle');
        const savedAddress = page
            .locator('label')
            .filter({ hasText: 'Rani Android' })
            .first();

        if ((await savedAddress.count()) > 0) {
            await savedAddress.click();
        }

        await expect(
            page.getByRole('heading', { name: /metode pengiriman/i }).first(),
        ).toBeVisible({ timeout: 30_000 });

        const shippingRate = page.locator('main input[type="radio"]').first();
        await expect(shippingRate).toBeAttached({ timeout: 60_000 });
        await chooseRate(shippingRate);
        await page
            .getByRole('button', { name: /lanjut ke pembayaran/i })
            .click();
        await expect(
            page.getByRole('heading', { name: /metode pembayaran/i }).first(),
        ).toBeVisible({ timeout: 30_000 });

        await page.locator('label').filter({ hasText: 'QRIS' }).first().click();
        await page.screenshot({
            path: `${evidence}/l4-018-web-checkout-payment.png`,
            fullPage: true,
        });
        await page
            .getByRole('button', { name: /bayar sekarang|buat pesanan/i })
            .click();

        const orderText = page.getByText(/#ORD-\d{8}-\d{6}/).first();
        await expect(orderText).toBeVisible({ timeout: 60_000 });
        const orderNumber = /ORD-\d{8}-\d{6}/.exec(
            (await orderText.textContent()) ?? '',
        )?.[0];
        expect(
            orderNumber,
            'order number on the Web success/payment page',
        ).toBeTruthy();
        await page.screenshot({
            path: `${evidence}/l4-018-web-order-placed.png`,
            fullPage: true,
        });

        await page.goto('/account/orders');
        await expect(page.getByText(orderNumber!).first()).toBeVisible({
            timeout: 20_000,
        });
        await page.screenshot({
            path: `${evidence}/l4-018-web-order-list.png`,
            fullPage: true,
        });
        writeFileSync(
            `${evidence}/l4-018-web-order-number.txt`,
            `${orderNumber}\n`,
        );
    });
});
