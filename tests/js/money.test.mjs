// Node's built-in test runner (`npm run test:js`); Node strips the helper's TypeScript types.
import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
    formatMoney,
    isNoDivisionCurrency,
} from '../../resources/js/lib/money.ts';

describe('formatMoney: an amount in the minor units the server stores', () => {
    it('shows a dollar amount with its cents', () => {
        // Checkout submits USD 6.49 (649); the page showed US$6 before.
        assert.equal(formatMoney(649, 'USD', 'en-US'), '$6.49');
        assert.equal(formatMoney(5000, 'usd', 'en-US'), '$50.00');
        assert.match(formatMoney(649, 'USD'), /^US\$\s?6,49$/u);
        assert.equal(formatMoney(-649, 'USD', 'en-US'), '-$6.49');
    });

    it('keeps rupiah whole, without a space after Rp', () => {
        assert.equal(formatMoney(15000, 'IDR'), 'Rp15.000');
        assert.equal(formatMoney(15000, ''), 'Rp15.000');
        assert.equal(isNoDivisionCurrency('IDR'), true);
        assert.equal(isNoDivisionCurrency('idr'), true);
    });

    it('keeps currencies without minor units whole', () => {
        assert.equal(formatMoney(1500, 'JPY', 'en-US'), '¥1,500');
        assert.equal(isNoDivisionCurrency('USD'), false);
    });
});
