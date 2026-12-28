// The browser's half of the rules App\Support\ErrorReport keeps on the server: both read the same examples.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import {
    browserName,
    cleanText,
    cleanUrl,
} from '../../resources/js/lib/error-privacy.ts';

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

    it('keeps the browser and the system of a user agent', () => {
        assert.equal(
            browserName(
                'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1 (Rini Putri; Jl. Anggrek 29)',
            ),
            'iPhone OS 18_1 Version/18.1 Safari/604.1',
        );
        assert.equal(
            browserName(
                'Mozilla/5.0 (Linux; Android 14; SM-A155F) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/159.0.0.0 Mobile Safari/537.36 Instagram 401.0.0.1',
            ),
            'Android 14 Chrome/159.0.0.0 Safari/537.36 Instagram 401.0.0.1',
        );
        assert.equal(browserName('Rini Putri'), '');
    });

    it('keeps the path of a page, not its query string or fragment', () => {
        assert.equal(
            cleanUrl('https://toko.test/shop/oraimo?q=siti#ulasan'),
            'https://toko.test/shop/oraimo',
        );
        assert.equal(cleanUrl('/login?email=siti@contoh.id'), '/login');
    });
});
