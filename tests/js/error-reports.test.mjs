// What the browser SDK would put on the wire, with our settings: read from the envelope, not from our filter.
import assert from 'node:assert/strict';
import { registerHooks } from 'node:module';
import { it } from 'node:test';

registerHooks({
    resolve: (name, context, next) =>
        next(
            name.startsWith('@/')
                ? new URL(
                      `../../resources/js/${name.slice(2)}.ts`,
                      import.meta.url,
                  ).href
                : name,
            context,
        ),
});

it('a browser error leaves with its place and without the buyer', async () => {
    const sent = [];
    globalThis.window = globalThis;
    globalThis.location = {
        href: 'https://toko.test/checkout?nama=Siti#alamat',
    };
    Object.defineProperty(globalThis, 'navigator', {
        value: { userAgent: 'Toko/2 (siti.aminah@contoh.id)' },
    });
    globalThis.fetch = async (_url, { body }) => {
        sent.push(
            typeof body === 'string' ? body : new TextDecoder().decode(body),
        );

        return new Response('{}');
    };

    const { addBreadcrumb, flush, getCurrentScope } =
        await import('@sentry/browser');
    const { capture, start } =
        await import('../../resources/js/lib/error-reports-client.ts');

    start({
        dsn: 'https://kunci@sentry.invalid/1',
        environment: 'staging',
        release: 'abc123',
    });
    getCurrentScope()
        .setUser({ username: 'Siti' })
        .setTag('pembeli', 'Siti')
        .setExtra('alamat', 'Siti')
        .setContext('pesanan', { nama: 'Siti' })
        .addAttachment({ filename: 'pesanan.txt', data: 'Siti' });
    addBreadcrumb({
        category: 'fetch',
        message: 'Siti',
        data: { url: '/api/alamat?nama=Siti', method: 'GET', body: 'Siti' },
    });

    const error = new TypeError('Gagal untuk siti.aminah@contoh.id');
    error.stack = `TypeError: Gagal\n    at simpan (https://toko.test/build/app.js?nama=Siti:12:7)`;
    capture(error, 'alamat');
    await flush(1000);

    assert.equal(sent.length, 1);
    assert.doesNotMatch(sent[0], /siti|pesanan/i);

    const [, header, report] = sent[0]
        .split('\n')
        .map((line) => JSON.parse(line));
    assert.equal(header.type, 'event');
    assert.equal(sent[0].trim().split('\n').length, 3);
    assert.equal(report.exception.values[0].value, 'Gagal untuk [disaring]');
    assert.deepEqual(report.exception.values[0].mechanism, {
        type: 'generic',
        handled: false,
    });
    assert.deepEqual(report.exception.values[0].stacktrace.frames, [
        {
            filename: 'https://toko.test/build/app.js',
            function: 'simpan',
            lineno: 12,
            colno: 7,
            in_app: true,
        },
    ]);
    assert.deepEqual(report.request, {
        url: 'https://toko.test/checkout',
        headers: { 'User-Agent': 'Toko/2 ([disaring])' },
    });
    assert.deepEqual(report.tags, { component: 'alamat' });
    assert.equal(report.breadcrumbs[0].data.url, '/api/alamat');
});
