// Node's built-in test runner (`npm run test:js`); Node strips the helper's TypeScript types.
import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { paidAfterRefunds } from '../../resources/js/lib/refunds.ts';

describe('paidAfterRefunds: what the buyer paid once money came back', () => {
    it('takes the refund off a paid order refunded in part', () => {
        assert.equal(
            paidAfterRefunds('partially_refunded', 330900, 30900),
            300000,
        );
    });

    it('reads nothing paid after a full refund', () => {
        assert.equal(paidAfterRefunds('refunded', 330900, 330900), 0);
    });

    it('claims no payment for a voided order whose late payment went back in part', () => {
        // Review 3 finding 5: the page read "Dibayar setelah dikembalikan Rp230.900".
        assert.equal(paidAfterRefunds('voided', 330900, 100000), null);
    });
});
