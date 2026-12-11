import { expect, test } from '@playwright/test';
import { apiClient, Evidence, makeFixtures, webSession, xsrf } from './support';
import type { Fixtures } from './support';

/**
 * L5-32 .. L5-38: the same checkout booted as production (APP_ENV=production,
 * APP_DEBUG=false, APP_URL on https, Komerce forced off so nothing leaves the
 * machine). Run through e2e/readiness/l5/prod-mode.sh, which restarts :8150
 * that way and back; without L5_PROD_MODE=1 these tests skip.
 */
test.skip(process.env.L5_PROD_MODE !== '1', 'run through e2e/readiness/l5/prod-mode.sh');

let fx: Fixtures;
const ev = new Evidence('config');
const leaks = /Whoops|Stack trace|vendor\/laravel|\/Users\/|"trace"|"file":|"exception":|SQLSTATE|APP_KEY|\.env/;

test.beforeAll(() => {
    fx = makeFixtures();
    ev.setContext(`fixtures run ${fx.run}; server booted with APP_ENV=production APP_DEBUG=false KOMERCE_ENABLED=false (APP_URL https for L5-34, http otherwise; see prod-mode.sh)`);
});

test.beforeEach(({}, info) => ev.begin(info.title));

test.afterEach(({}, info) => ev.flush(info.status ?? 'unknown'));

test('L5-32 error pages and API errors leak no internals with APP_DEBUG=false', async () => {
    const guest = await webSession(null);
    const notFound = await ev.record('L5-32 GET /does-not-exist', await guest.get('/does-not-exist'));
    expect(notFound.status()).toBe(404);
    expect(await notFound.text()).not.toMatch(leaks);

    const api = await apiClient(fx.b.token);

    for (const [label, res] of [
        ['GET /api/v1/orders/ORD-NOPE', await api.get('/api/v1/orders/ORD-NOPE')],
        ['GET /api/v1/auth/me without token', await (await apiClient()).get('/api/v1/auth/me')],
        ['POST /api/v1/cart/items {product_id: [1]}', await api.post('/api/v1/cart/items', { data: { product_id: [1] } })],
    ] as const) {
        await ev.record(`L5-32 ${label}`, res);
        expect.soft(await res.text(), label).not.toMatch(leaks);
    }

    // A page that throws in this build (/cpanel/setting/team, see the report) shows the generic 500 page.
    const staff = await webSession(fx.staff2fa.email, fx.password);
    const boom = await ev.record('L5-32 GET /cpanel/setting/team (throws in this build)', await staff.get('/cpanel/setting/team'));
    ev.note(`L5-32 /cpanel/setting/team answered ${boom.status()}`);

    if (boom.status() >= 500) {
        expect(await boom.text()).not.toMatch(leaks);
    }
});

test('L5-33 security headers on storefront, account, /cpanel and API responses', async () => {
    const guest = await webSession(null);
    const customer = await webSession(fx.a.email, fx.password);
    const pages: Array<[string, Awaited<ReturnType<typeof guest.get>>]> = [
        ['GET / (guest)', await guest.get('/')],
        ['GET /login (guest)', await guest.get('/login')],
        ['GET /cpanel/login (guest)', await guest.get('/cpanel/login')],
        ['GET /account/orders (customer)', await customer.get('/account/orders')],
        ['GET /api/v1/catalog/home', await (await apiClient()).get('/api/v1/catalog/home')],
    ];

    for (const [label, res] of pages) {
        const h = res.headers();
        const line = ['x-frame-options', 'content-security-policy', 'x-content-type-options', 'referrer-policy', 'strict-transport-security', 'x-powered-by']
            .map((name) => `${name}=${h[name] ?? '-'}`)
            .join(' ');
        ev.note(`L5-33 ${label} -> ${res.status()} ${line}`);

        if (!label.includes('/api/')) {
            const framing = h['x-frame-options'] ?? (h['content-security-policy'] ?? '').match(/frame-ancestors[^;]*/)?.[0];
            expect.soft(framing, `${label}: other sites cannot frame it`).toBeTruthy();
        }

        expect.soft(h['x-content-type-options'], `${label}: nosniff`).toBe('nosniff');
    }
});

test('L5-34 session and XSRF cookies are Secure, HttpOnly where readable scripts do not need them, and SameSite', async () => {
    const guest = await webSession(null);
    const res = await guest.get('/login');
    const cookies = res.headersArray().filter((h) => h.name.toLowerCase() === 'set-cookie').map((h) => h.value);

    for (const cookie of cookies) {
        ev.note(`L5-34 Set-Cookie ${cookie.replace(/=[^;]+/, '=<value>')}`);
    }

    const session = cookies.find((c) => /session=/i.test(c)) ?? '';
    const xsrfCookie = cookies.find((c) => c.startsWith('XSRF-TOKEN=')) ?? '';
    expect(session).toMatch(/httponly/i);
    expect(session).toMatch(/samesite=lax/i);
    expect.soft(session, 'session cookie is Secure when the site is served over https').toMatch(/;\s*secure/i);
    expect.soft(xsrfCookie, 'XSRF cookie is Secure when the site is served over https').toMatch(/;\s*secure/i);
});

test('L5-35 production login throttle: 5 a minute per e-mail and IP', async () => {
    const web = await webSession(null);
    const statuses: number[] = [];

    for (let i = 1; i <= 6; i++) {
        statuses.push((await web.post('/login', { form: { email: fx.b.email, password: `wrong-${i}` }, headers: await xsrf(web) })).status());
    }

    ev.note(`L5-35 POST /login wrong password x6 -> ${statuses.join(', ')}`);
    expect(statuses[5]).toBe(429);
});

test('L5-36 CORS: the token API answers any origin without credentials; web routes send no CORS grant', async () => {
    const api = await apiClient();
    const preflight = await ev.record('L5-36 OPTIONS /api/v1/auth/login Origin evil.example', await api.fetch('/api/v1/auth/login', {
        method: 'OPTIONS',
        headers: { Origin: 'https://evil.example', 'Access-Control-Request-Method': 'POST', 'Access-Control-Request-Headers': 'content-type,authorization' },
    }));
    const h = preflight.headers();
    ev.note(`L5-36 preflight allow-origin=${h['access-control-allow-origin'] ?? '-'} allow-credentials=${h['access-control-allow-credentials'] ?? '-'}`);
    expect(h['access-control-allow-credentials']).toBeUndefined();

    const web = await webSession(fx.a.email, fx.password);
    const account = await web.get('/account/orders', { headers: { Origin: 'https://evil.example' } });
    ev.note(`L5-36 GET /account/orders Origin evil.example allow-origin=${account.headers()['access-control-allow-origin'] ?? '-'}`);
    expect(account.headers()['access-control-allow-origin']).toBeUndefined();
});

test('L5-37 Komerce switched off: every Komerce webhook is acknowledged and nothing is processed', async () => {
    const hook = await apiClient();

    for (const url of ['/webhooks/komerce/payment', '/webhooks/komerce/delivery', '/webhooks/komerce/qrisly']) {
        const res = await ev.record(`L5-37 POST ${url} (product switched off)`, await hook.post(url, {
            data: { payment_id: fx.a.order.payment_reference, order_no: 'x', status: 'PAID', event: 'payment.success' },
        }));
        expect.soft(res.status(), url).toBe(200);
        expect.soft(await res.text(), url).toContain('disabled');
    }
});

test('L5-38 development tools are not reachable in production', async () => {
    const guest = await webSession(null);

    for (const [method, url] of [['POST', '/_boost/browser-logs'], ['GET', '/telescope'], ['GET', '/_debugbar/open'], ['GET', '/horizon'], ['GET', '/up']] as const) {
        const res = await ev.record(`L5-38 ${method} ${url}`, await guest.fetch(url, { method, headers: await xsrf(guest), data: method === 'POST' ? { logs: [] } : undefined }));

        if (url === '/up') {
            expect.soft(res.status()).toBe(200);
            expect.soft(await res.text()).not.toMatch(leaks);
        } else {
            expect.soft([404, 405, 419], `${url} is not served`).toContain(res.status());
        }
    }
});
