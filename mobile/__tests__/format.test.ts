/// <reference types="node" />
import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { currencyMinorUnits, formatIdr, formatMoney } from '@/lib/format';

describe('format: money in the currency it is stored in', () => {
  it('keeps rupiah whole, with dot grouping', () => {
    assert.equal(formatMoney(1500000, 'IDR'), 'Rp1.500.000');
    assert.equal(formatMoney(1500000), 'Rp1.500.000');
    assert.equal(formatMoney(1500000, 'idr'), formatIdr(1500000));
    assert.equal(currencyMinorUnits('IDR'), 0);
  });

  it('shows a dollar amount stored in cents with its cents', () => {
    // The API sends USD 50.00 as 5000 and USD 6.49 as 649 (Shopper stores hundredths).
    assert.equal(formatMoney(5000, 'USD'), 'USD 50.00');
    assert.equal(formatMoney(649, 'usd'), 'USD 6.49');
    assert.equal(formatMoney(123456789, 'USD'), 'USD 1,234,567.89');
    assert.equal(formatMoney(5, 'EUR'), 'EUR 0.05');
    assert.equal(currencyMinorUnits('USD'), 2);
  });

  it('keeps currencies without minor units whole', () => {
    assert.equal(formatMoney(1500, 'JPY'), 'JPY 1,500');
    assert.equal(currencyMinorUnits('JPY'), 0);
  });

  it('prints a real minus sign and treats a missing amount as zero', () => {
    assert.equal(formatMoney(-649, 'USD'), '−USD 6.49');
    assert.equal(formatMoney(null, 'USD'), 'USD 0.00');
    assert.equal(formatMoney(undefined, 'USD'), 'USD 0.00');
    assert.equal(formatMoney(-0.4, 'USD'), 'USD 0.00');
  });
});
