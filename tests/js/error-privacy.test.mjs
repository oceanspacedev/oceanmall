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

    it('keeps the path of a page, not its query string or fragment', () => {
        assert.equal(
            cleanUrl('https://toko.test/shop/oraimo?q=siti#ulasan'),
            'https://toko.test/shop/oraimo',
        );
        assert.equal(cleanUrl('/login?email=siti@contoh.id'), '/login');
    });
});
