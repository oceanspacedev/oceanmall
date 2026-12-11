import { expect, test } from '@playwright/test';
import {
    customerPassword,
    loginCustomer,
    placeOrder,
    probe,
    readState,
    saveEvidence,
} from './helpers';

/**
 * L1-016: every virtual account bank offered at checkout gets a VA from the Komerce sandbox.
 * One order per bank (BCA is L1-007), each cancelled by the customer afterwards so its stock
 * goes back on sale.
 */
const ALL_BANKS = [
    'BRI Virtual Account',
    'Mandiri Virtual Account',
    'BNI Virtual Account',
    'Permata Virtual Account',
    'BSI Virtual Account',
    'CIMB Niaga Virtual Account',
    'Danamon Virtual Account',
    'Bank Neo Commerce Virtual Account',
    'SMBC Indonesia Virtual Account',
];
// A rerun can name the banks still to check, e.g. L1_BANKS="Danamon Virtual Account".
const BANKS = process.env.L1_BANKS ? process.env.L1_BANKS.split(',').map((b) => b.trim()) : ALL_BANKS;

test('L1-016 every VA bank offered at checkout issues a virtual account', async ({ page }) => {
    test.setTimeout(900_000);
    await loginCustomer(page, readState().recoveryCustomer, customerPassword);
    const rows: string[] = [];
    const failed: string[] = [];

    for (const bank of BANKS) {
        const number = await placeOrder(page, { items: [{ slug: 'oraimo-cannon-charger-18w-pd-2-0-ocw-e5184' }], method: bank });
        const text = await page.locator('main').innerText();
        const order = probe(number);
        const instructions = ((order.order.metadata as { komerce?: { payment_instructions?: Record<string, unknown> } }).komerce?.payment_instructions ?? {});
        const va = String(instructions.virtual_account_number ?? '');
        const ok = va !== '' && text.includes(va);
        rows.push(`${bank.padEnd(36)} ${number}  bank_code=${String(instructions.bank_code ?? '-').padEnd(8)} va=${va || '(none)'}  ${ok ? 'VA shown' : 'NO VA'}`);

        if (!ok) {
            failed.push(bank);
        }

        // Release the stock again (customer cancel is limited to 10 a minute).
        await page.waitForTimeout(7_000);
        await page.goto(`/account/orders/${order.order.id}`);
        await page.getByRole('button', { name: 'Batalkan pesanan' }).click();
        await page.getByRole('button', { name: 'Ya, batalkan pesanan' }).click();
        await expect(page.locator('main')).toContainText(/Dibatalkan/);
        saveEvidence(`L1-016-va-banks${process.env.L1_BANKS ? '-rerun' : ''}.txt`, rows.join('\n'));
    }

    expect(failed, `banks without a VA: ${failed.join(', ')}`).toEqual([]);
});
