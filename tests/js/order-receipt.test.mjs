// The buyer's order summary reads top to bottom: the lines add up to the total paid, and money
// sent back comes after it, with what the buyer kept paying. One amount to pay per receipt.
// Web (account order page) and app (order screen) alike.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';

const read = (path) =>
    readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8');

/** The part of `source` from `start` to the first `end` after it. */
const section = (source, start, end) => {
    const from = source.indexOf(start);
    assert.ok(from >= 0, `${start} not found`);

    return source.slice(from, source.indexOf(end, from));
};

const inOrder = (source, labels) => {
    const at = labels.map((label) => source.indexOf(label));
    at.forEach((index, i) => assert.ok(index >= 0, `${labels[i]} not found`));
    assert.deepEqual(
        [...at].sort((a, b) => a - b),
        at,
        `expected in this order: ${labels.join(' / ')}`,
    );
};

describe('the order summary puts refunds under the total', () => {
    it('web', () => {
        const summary = section(
            read('resources/js/pages/account/order-show.vue'),
            '<CardTitle>Ringkasan pesanan</CardTitle>',
            '</dl>',
        );

        inOrder(summary, [
            'Pajak',
            '>Total</dt>',
            'Sudah dikembalikan',
            'Dibayar setelah dikembalikan',
        ]);
        assert.equal(summary.match(/border-t/g)?.length, 1);
        assert.match(
            summary,
            /v-if="paidAfterRefund !== null"[\s\S]*?Dibayar setelah dikembalikan/,
        );
    });

    it('app', () => {
        const summary = section(
            read('mobile/app/order/[number].tsx'),
            '<Section title="Rincian pembayaran">',
            '</Section>',
        );

        inOrder(summary, [
            "'Pajak (termasuk PPN)'",
            'label="Total belanja"',
            'label="Sudah dikembalikan"',
            'label="Dibayar setelah dikembalikan"',
            'label="Akan kami kembalikan"',
        ]);
        assert.equal(summary.match(/\bstrong\b/g)?.length, 1);
        assert.match(
            summary,
            /paidAfterRefund !== null \? \([\s\S]*?label="Dibayar setelah dikembalikan"/,
        );
    });
});
