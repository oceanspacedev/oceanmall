// The browser's half of the rules App\Support\ErrorReport keeps on the server: both read the same examples.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import { cleanText, cleanUrl } from '../../resources/js/lib/error-privacy.ts';

const texts = JSON.parse(
    readFileSync(new URL('../Fixtures/error-texts.json', import.meta.url)),
);

describe('an error report from the browser names nobody', () => {
    for (const { said, sent } of texts) {
        it(said.split('\n')[0], () => assert.equal(cleanText(said), sent));
    }

    it('cuts a long text at a word, without holding the page', () => {
        const began = performance.now();

        assert.equal(
            cleanText(`Gagal ${'a'.repeat(490)} siti.aminah@contoh.id`),
            `Gagal ${'a'.repeat(490)} ...`,
        );
        cleanText('a.'.repeat(500_000));
        assert.ok(performance.now() - began < 200);
    });

    it('keeps the path of a page, not its query string or fragment', () => {
        assert.equal(
            cleanUrl('https://toko.test/shop/oraimo?q=siti#ulasan'),
            'https://toko.test/shop/oraimo',
        );
        assert.equal(cleanUrl('/login?email=siti@contoh.id'), '/login');
    });
});
