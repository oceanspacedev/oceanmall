import { expect, test } from '@playwright/test';
import { loginAsCustomer } from '../../helpers/qa';

test('L2-016 shows cancellation first when the order retains a shipping status', async ({ page }) => {
    const orderNumber = process.env.QA_L2_CANCELLED_ORDER_NUMBER ?? 'ORD-20261211-000057';
    await loginAsCustomer(page);
    await page.goto('/account/orders');
    const order = page.getByRole('listitem').filter({ hasText: orderNumber });
    await expect(order.getByText('Dibatalkan', { exact: true }).first()).toBeVisible();
    await expect(order.getByText('Dalam pengiriman', { exact: true })).toHaveCount(0);
});
