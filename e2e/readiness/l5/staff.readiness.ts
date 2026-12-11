import { expect, test } from '@playwright/test';
import type { APIRequestContext } from '@playwright/test';
import { baseURL, Evidence, makeFixtures, php, totp, webSession, xsrf } from './support';
import type { Fixtures } from './support';

/**
 * L5-10 .. L5-14: who reaches /cpanel. A signed-out visitor, a storefront
 * customer and a `manager` holding no permission, against every /cpanel page,
 * the staff controllers registered in routes/web.php, and a Livewire update
 * replaying a snapshot an administrator's page handed out.
 */
let fx: Fixtures;
const ev = new Evidence('staff');

test.beforeAll(() => {
    fx = makeFixtures();
    ev.setContext(`fixtures run ${fx.run}: customer=${fx.a.email} manager=${fx.manager.email} order #${fx.a.order.id}`);
});

test.beforeEach(({}, info) => ev.begin(info.title));

test.afterEach(({}, info) => ev.flush(info.status ?? 'unknown'));

function pages(): string[] {
    const order = fx.a.order.id;

    return [
        '/cpanel/dashboard',
        '/cpanel/orders',
        `/cpanel/orders/${order}/detail`,
        '/cpanel/orders/abandoned-carts',
        '/cpanel/orders/allocation-logs',
        '/cpanel/orders/disputes',
        '/cpanel/orders/payment-proofs',
        '/cpanel/orders/returns',
        '/cpanel/orders/shipments',
        '/cpanel/customers',
        '/cpanel/customers/create',
        `/cpanel/customers/${fx.a.id}/show`,
        '/cpanel/products',
        '/cpanel/products/1/edit',
        '/cpanel/products/attributes',
        '/cpanel/products/tags',
        '/cpanel/categories',
        '/cpanel/brands',
        '/cpanel/collections',
        '/cpanel/discounts',
        '/cpanel/reviews',
        '/cpanel/reports/finance',
        '/cpanel/integrations/csa',
        '/cpanel/setting',
        '/cpanel/setting/general',
        '/cpanel/setting/carriers',
        '/cpanel/setting/payment-methods',
        '/cpanel/setting/currencies',
        '/cpanel/setting/legal',
        '/cpanel/setting/locations',
        '/cpanel/setting/locations/create',
        '/cpanel/setting/taxes',
        '/cpanel/setting/zones',
        '/cpanel/setting/team',
        '/cpanel/setting/team/roles/2',
        '/cpanel/setting/analytics',
    ];
}

function staffControllers(): string[] {
    const A = fx.a.order;

    return [
        `/cpanel/orders/${A.id}/invoice`,
        `/cpanel/orders/${A.id}/packing-slip`,
        `/cpanel/orders/${A.id}/fulfillment/label`,
        '/cpanel/orders/warehouse/pick-list',
        `/cpanel/orders/warehouse/bulk-labels?orders=${A.id}`,
        '/cpanel/reports/finance/export',
        `/cpanel/orders/${A.id}/payment-proofs/${A.proof_id}`,
        `/cpanel/orders/${A.id}/returns/${A.return_id}/evidence/0`,
    ];
}

async function sweep(who: string, ctx: APIRequestContext, urls: string[]): Promise<Map<string, number>> {
    const seen = new Map<string, number>();

    for (const url of urls) {
        const res = await ev.record(`GET ${url} as ${who}`, await ctx.get(url));
        seen.set(url, res.status());
    }

    return seen;
}

test('L5-10 a signed-out visitor reaches no /cpanel page or staff file', async () => {
    const guest = await webSession(null);
    const seen = await sweep('guest', guest, [...pages(), ...staffControllers()]);

    for (const [url, status] of seen) {
        expect.soft(status, url).toBe(302);
    }

    const override = await ev.record(
        `L5-10 POST /cpanel/orders/${fx.a.order.id}/fulfillment/override-allocation as guest`,
        await guest.post(`/cpanel/orders/${fx.a.order.id}/fulfillment/override-allocation`, { headers: await xsrf(guest) }),
    );
    expect.soft(override.status()).toBe(302);
    expect.soft(override.headers()['location'] ?? '').toContain('/login');
});

test('L5-11 a storefront customer reaches no /cpanel page or staff file', async () => {
    const customer = await webSession(fx.a.email, fx.password);
    const seen = await sweep('customer A', customer, [...pages(), ...staffControllers()]);

    for (const [url, status] of seen) {
        expect.soft([302, 403], url).toContain(status);
    }

    const override = await ev.record(
        `L5-11 POST /cpanel/orders/${fx.a.order.id}/fulfillment/override-allocation as customer`,
        await customer.post(`/cpanel/orders/${fx.a.order.id}/fulfillment/override-allocation`, {
            form: { inventory_id: '1' },
            headers: await xsrf(customer),
        }),
    );
    expect.soft([302, 403]).toContain(override.status());
});

function snapshots(html: string): Array<{ name: string; snapshot: string }> {
    return [...html.matchAll(/wire:snapshot="([^"]+)"/g)].map((m) => {
        const snapshot = m[1].replace(/&quot;/g, '"').replace(/&#039;/g, "'").replace(/&amp;/g, '&');

        return { name: JSON.parse(snapshot).memo?.name ?? '?', snapshot };
    });
}

async function livewireUpdate(who: string, ctx: APIRequestContext, name: string, snapshot: string) {
    return ev.record(
        `POST /livewire/update (${name} re-render) as ${who}`,
        await ctx.post('/livewire/update', {
            data: { components: [{ snapshot, updates: {}, calls: [] }] },
            headers: { ...(await xsrf(ctx)), 'X-Livewire': 'true', 'Content-Type': 'application/json', Accept: 'application/json' },
        }),
    );
}

test('L5-12 a Livewire snapshot from a staff page is refused to a customer, a guest and a demoted staff member', async () => {
    // An administrator's order page hands out snapshots of its components.
    const admin = await webSession(fx.admin.email, fx.password);
    const page = await admin.get(`/cpanel/orders/${fx.a.order.id}/detail`);
    expect(page.status()).toBe(200);
    const found = snapshots(await page.text());
    ev.note(`L5-12 components on /cpanel/orders/${fx.a.order.id}/detail: ${found.map((f) => f.name).join(', ')}`);
    const customerPanel = found.find((f) => f.name.includes('order-customer')) ?? found[0];

    const control = await livewireUpdate('administrator', admin, customerPanel.name, customerPanel.snapshot);
    expect(control.status(), 'control: the administrator can re-render their own snapshot').toBe(200);
    expect(await control.text(), 'the panel shows the customer e-mail').toContain(fx.a.email);

    const customer = await webSession(fx.b.email, fx.password);
    const replay = await livewireUpdate('customer B', customer, customerPanel.name, customerPanel.snapshot);
    expect.soft([401, 403, 419]).toContain(replay.status());
    expect.soft(await replay.text(), 'customer B never sees customer A e-mail').not.toContain(fx.a.email);

    const guest = await webSession(null);
    const anonymous = await livewireUpdate('guest', guest, customerPanel.name, customerPanel.snapshot);
    expect.soft([401, 403, 419]).toContain(anonymous.status());

    // A staff member whose role is removed while a /cpanel tab is still open.
    const leaver = await webSession(fx.staffdemote.email, fx.password);
    const leaverPage = await leaver.get(`/cpanel/orders/${fx.a.order.id}/detail`);
    expect(leaverPage.status()).toBe(200);
    const held = snapshots(await leaverPage.text()).find((f) => f.name === customerPanel.name) ?? customerPanel;
    php(`App\\Models\\User::find(${fx.staffdemote.id})->syncRoles(['user']); echo 'demoted';`);
    ev.note(`L5-12 ${fx.staffdemote.email} demoted to role user`);

    const stale = await livewireUpdate('demoted staff', leaver, held.name, held.snapshot);
    expect.soft([401, 403, 419]).toContain(stale.status());
    expect.soft(await stale.text(), 'a demoted staff member no longer sees customer data').not.toContain(fx.a.email);
});

test('L5-13 a manager without permissions: which pages and staff files open', async () => {
    const manager = await webSession(fx.manager.email, fx.password);
    const seen = await sweep('manager (no permissions)', manager, [...pages(), ...staffControllers()]);
    const open = [...seen].filter(([, status]) => status === 200).map(([url]) => url);
    ev.note(`L5-13 manager opened: ${open.join(', ') || 'nothing'}`);

    // Pages that hold customer data or money need an order/finance permission.
    for (const url of [
        `/cpanel/orders/${fx.a.order.id}/detail`,
        '/cpanel/orders',
        '/cpanel/customers',
        `/cpanel/customers/${fx.a.id}/show`,
        '/cpanel/reports/finance',
        '/cpanel/orders/payment-proofs',
        ...staffControllers(),
    ]) {
        expect.soft(seen.get(url), `${url} without a permission`).not.toBe(200);
    }
});

test('L5-14 a staff administrator with /cpanel two-factor must pass it, whatever login page is used', async () => {
    // The /cpanel login asks for the code. The storefront /login shares the same
    // `web` guard: it must not hand out a session that opens /cpanel without it.
    const staff = await webSession(null);
    const login = await ev.record(
        `L5-14 POST /login (password only) as ${fx.staff2fa.email}`,
        await staff.post('/login', { form: { email: fx.staff2fa.email, password: fx.password }, headers: await xsrf(staff) }),
    );
    ev.note(`L5-14 storefront login answered ${login.status()} -> ${login.headers()['location'] ?? ''}`);

    const dashboard = await ev.record('L5-14 GET /cpanel/dashboard after storefront login', await staff.get('/cpanel/dashboard'));
    expect(dashboard.status(), '/cpanel must not open without the second factor').not.toBe(200);

    const orders = await ev.record('L5-14 GET /cpanel/orders after storefront login', await staff.get('/cpanel/orders'));
    expect(orders.status()).not.toBe(200);

    // The /cpanel second-factor step: a wrong code keeps it closed, the right one opens it.
    const wrong = await ev.record('L5-14 POST /cpanel/two-factor-challenge wrong code', await staff.post('/cpanel/two-factor-challenge', {
        form: { code: '000000' },
        headers: { ...(await xsrf(staff)), Referer: `${baseURL}/cpanel/two-factor-challenge` },
    }));
    expect(wrong.headers()['location'] ?? '').toContain('/cpanel/two-factor-challenge');
    expect((await staff.get('/cpanel/orders')).status()).not.toBe(200);

    const right = await ev.record('L5-14 POST /cpanel/two-factor-challenge current authenticator code', await staff.post('/cpanel/two-factor-challenge', {
        form: { code: totp(fx.totp_secret) },
        headers: await xsrf(staff),
    }));
    expect(right.status()).toBe(302);
    const open = await ev.record('L5-14 GET /cpanel/orders after the code', await staff.get('/cpanel/orders'));
    expect(open.status()).toBe(200);
});
