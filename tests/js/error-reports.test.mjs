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

it('browser errors leave with their place and without the buyer', async () => {
    const sent = [];
    const page = new EventTarget();
    globalThis.window = globalThis;
    globalThis.addEventListener = page.addEventListener.bind(page);
    globalThis.removeEventListener = page.removeEventListener.bind(page);
    globalThis.document = {
        readyState: 'loading',
        querySelector: () => ({
            content: JSON.stringify({
                dsn: 'https://kunci@sentry.invalid/1',
                environment: 'staging',
                release: 'abc123',
            }),
        }),
    };
    globalThis.location = {
        href: 'https://toko.test/checkout?nama=Siti#alamat',
    };
    Object.defineProperty(globalThis, 'navigator', {
        value: { userAgent: 'Chrome/159.0 (Siti Aminah)' },
    });
    globalThis.fetch = async (_url, { body }) => {
        sent.push(
            typeof body === 'string' ? body : new TextDecoder().decode(body),
        );

        return new Response('{}');
    };

    const { addBreadcrumb, flush, getCurrentScope } =
        await import('@sentry/browser');
    const { startErrorReports } =
        await import('../../resources/js/lib/error-reports.ts');

    // The first page fails to load: there is no Vue app yet, and no SDK.
    const app = { config: {} };
    const watchComponents = startErrorReports();
    page.dispatchEvent(
        Object.assign(new Event('unhandledrejection'), {
            reason: new SyntaxError("Unexpected token '<'"),
        }),
    );
    page.dispatchEvent(new Event('load'));
    await until(() => sent.length === 1);
    assert.equal(
        reportIn(sent.pop()).exception.values[0].value,
        "Unexpected token '<'",
    );

    watchComponents(app);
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
    // What the build writes into a chunk once its source map is at Sentry.
    globalThis._sentryDebugIds = {
        'Error\n    at https://toko.test/build/app.js?nama=Siti:1:1':
            '6f1c0c8e-0000-4000-8000-000000000001',
    };
    app.config.errorHandler(error, { $options: { __name: 'alamat' } });
    await flush(1000);

    assert.equal(sent.length, 1);
    assert.doesNotMatch(sent[0], /siti|pesanan/i);

    const report = reportIn(sent[0]);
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
    assert.deepEqual(report.debug_meta.images, [
        {
            type: 'sourcemap',
            code_file: 'https://toko.test/build/app.js',
            debug_id: '6f1c0c8e-0000-4000-8000-000000000001',
        },
    ]);
    assert.deepEqual(report.request, {
        url: 'https://toko.test/checkout',
        headers: { 'User-Agent': 'Chrome/159.0' },
    });
    assert.deepEqual(report.tags, { component: 'alamat' });
    assert.equal(report.breadcrumbs.at(-1).data.url, '/api/alamat');

    // What could not be filtered stays in the browser: only a count of dropped reports leaves.
    getCurrentScope().addEventProcessor(() => {
        throw new RangeError('Siti Aminah');
    });
    app.config.errorHandler(new TypeError('Gagal'), { $options: {} });
    await flush(1000);
    assert.doesNotMatch(sent.slice(1).join(), /siti|"exception"/i);
});

/** An envelope of one event: its header, the event's header and the event. */
function reportIn(envelope) {
    const lines = envelope.trim().split('\n');
    assert.equal(lines.length, 3);

    return JSON.parse(lines[2]);
}

async function until(done) {
    for (let tries = 0; !done() && tries < 200; tries++) {
        await new Promise((resolve) => setTimeout(resolve, 10));
    }
}
