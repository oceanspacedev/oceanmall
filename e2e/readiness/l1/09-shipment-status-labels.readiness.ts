import { expect, test } from '@playwright/test';
import { customerPassword, loginCustomer, screenshot } from './helpers';

/**
 * D-L1-008: the customer's order page showed raw English shipment statuses ("Labeled",
 * "Delivered", "Pending") in an Indonesian storefront. It now uses the app's wording.
 */
test('D-L1-008 the order page names shipment statuses in Indonesian', async ({ page }) => {
    // ORD-20261211-000052: the first BCA VA order, delivered (lane L1 run of 2026-12-11).
    await loginCustomer(page, 'l1-va-1796967662621@mailinator.com', customerPassword);
    await page.goto('/account/orders/52');
    const parcel = page.locator('main').getByText('Paket 1').locator('xpath=ancestor::div[2]');
    await expect(parcel).toContainText('Tiba di tujuan');
    await expect(parcel).not.toContainText('Delivered');
    await screenshot(page, 'D-L1-008-status-label');
});
