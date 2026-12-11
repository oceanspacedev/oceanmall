import { expect, test } from '@playwright/test';
import type { APIRequestContext } from '@playwright/test';
import { apiClient, baseURL, Evidence, makeFixtures, tinyPng, webSession, xsrf } from './support';
import type { Fixtures } from './support';

/**
 * L5-1 .. L5-9: one customer (B) against another customer's (A) orders,
 * addresses, shipments, payment proofs, returns, notifications and cart, on
 * the Web routes and on /api/v1. Every probe must be refused and leave A's
 * records as they were.
 */
let fx: Fixtures;
const ev = new Evidence('object-access');
const denied = [403, 404];

test.beforeAll(() => {
    fx = makeFixtures();
    ev.setContext(`fixtures run ${fx.run}: A=${fx.a.email} order ${fx.a.order.number} (#${fx.a.order.id}), B=${fx.b.email} order ${fx.b.order.number} (#${fx.b.order.id})`);
});

test.beforeEach(({}, info) => ev.begin(info.title));

test.afterEach(({}, info) => ev.flush(info.status ?? 'unknown'));

async function webAs(email: string): Promise<APIRequestContext> {
    return webSession(email, fx.password);
}

test('L5-1 web: B cannot read A order, invoice, success page, proof, return evidence', async () => {
    const b = await webAs(fx.b.email);
    const A = fx.a.order;
    const B = fx.b.order;
    const reads = [
        `/account/orders/${A.id}`,
        `/account/orders/${A.id}/invoice`,
        `/checkout/success/${A.id}`,
        `/account/orders/${A.id}/payment-proofs/${A.proof_id}`,
        `/account/orders/${B.id}/payment-proofs/${A.proof_id}`,
        `/account/orders/${A.id}/returns/${A.return_id}/evidence/0`,
        `/account/orders/${B.id}/returns/${A.return_id}/evidence/0`,
    ];

    for (const url of reads) {
        const res = await ev.record(`L5-1 GET ${url} as B (web)`, await b.get(url));
        expect.soft(denied, url).toContain(res.status());
    }

    // Control: B can read B's own order and proof.
    const own = await ev.record(`L5-1 control GET /account/orders/${B.id} as B`, await b.get(`/account/orders/${B.id}`));
    expect(own.status()).toBe(200);
    const ownProof = await ev.record(
        `L5-1 control GET own proof as B`,
        await b.get(`/account/orders/${B.id}/payment-proofs/${B.proof_id}`),
    );
    expect(ownProof.status()).toBe(200);

    // The signed customer invoice without a signature, and with a forged one.
    const guest = await webSession(null);

    for (const url of [`/orders/${A.number}/invoice/signed`, `/orders/${A.number}/invoice/signed?signature=deadbeef`]) {
        const res = await ev.record(`L5-1 GET ${url} as guest`, await guest.get(url));
        expect.soft(res.status(), url).toBe(403);
    }

    // The private disk is served at /storage only with a valid temporary-URL signature.
    for (const url of [`/storage/${A.proof_path}`, `/storage/${A.evidence_path}`, `/storage/../.env`, '/storage/%2e%2e/%2e%2e/.env']) {
        const res = await ev.record(`L5-1 GET ${url} as guest`, await guest.get(url));
        expect.soft([403, 404], url).toContain(res.status());
    }
});

test('L5-2 web: B cannot act on A order', async () => {
    const b = await webAs(fx.b.email);
    const A = fx.a.order;
    const B = fx.b.order;
    const posts: Array<[string, Record<string, unknown> | undefined]> = [
        [`/account/orders/${A.id}/cancel`, { reason: 'l5' }],
        [`/account/orders/${A.id}/retry-payment`, undefined],
        [`/account/orders/${A.id}/sync-payment`, undefined],
        [`/account/orders/${A.id}/confirm-received`, undefined],
        [`/account/orders/${A.id}/shipments/${A.shipment_id}/track`, undefined],
        [`/account/orders/${B.id}/shipments/${A.shipment_id}/track`, undefined],
    ];

    for (const [url, form] of posts) {
        const res = await ev.record(
            `L5-2 POST ${url} as B (web)`,
            await b.post(url, { form: form as Record<string, string> | undefined, headers: await xsrf(b) }),
        );
        expect.soft(denied, url).toContain(res.status());
    }

    const ret = await ev.record(
        `L5-2 POST /account/orders/${A.id}/returns as B (web)`,
        await b.post(`/account/orders/${A.id}/returns`, {
            multipart: { reason: 'damaged', 'items[0][order_item_id]': String(A.item_ids[0]), 'items[0][qty]': '1' },
            headers: await xsrf(b),
        }),
    );
    expect.soft(denied).toContain(ret.status());

    const proof = await ev.record(
        `L5-2 POST /account/orders/${A.id}/payment-proof as B (web)`,
        await b.post(`/account/orders/${A.id}/payment-proof`, {
            multipart: { proof: { name: 'x.png', mimeType: 'image/png', buffer: tinyPng } },
            headers: await xsrf(b),
        }),
    );
    expect.soft(denied).toContain(proof.status());

    // A's order is unchanged, seen through A's own API.
    const a = await apiClient(fx.a.token);
    const after = await ev.record(`L5-2 check GET /api/v1/orders/${A.number} as A`, await a.get(`/api/v1/orders/${A.number}`));
    const body = await after.json();
    const order = body.data ?? body;
    expect(order.status).toBe('new');
    expect(order.payment_status).toBe('pending');
});

test('L5-3 web: B cannot change A saved addresses or mark A notifications read', async () => {
    const b = await webAs(fx.b.email);
    const A = fx.a.order;
    const addressCalls: Array<['patch' | 'delete', string]> = [
        ['patch', `/account/addresses/${A.saved_address_id}`],
        ['patch', `/account/addresses/${A.saved_address_id}/default-shipping`],
        ['patch', `/account/addresses/${A.saved_address_id}/default-billing`],
        ['delete', `/account/addresses/${A.saved_address_id}`],
    ];

    for (const [method, url] of addressCalls) {
        const res = await ev.record(
            `L5-3 ${method.toUpperCase()} ${url} as B (web)`,
            await b.fetch(url, {
                method,
                form: { first_name: 'Hacked', last_name: 'ByB', street_address: 'X', postal_code: '1', city: 'X' },
                headers: await xsrf(b),
            }),
        );
        expect.soft(denied, url).toContain(res.status());
    }

    const read = await ev.record(
        `L5-3 POST /account/notifications/${A.notification_id}/read as B (web)`,
        await b.post(`/account/notifications/${A.notification_id}/read`, { headers: await xsrf(b) }),
    );
    expect.soft(denied).toContain(read.status());

    const a = await apiClient(fx.a.token);
    const addresses = await (await a.get('/api/v1/addresses')).json();
    const mine = (addresses.data ?? addresses).find((x: { id: number }) => x.id === A.saved_address_id);
    ev.note(`L5-3 check: A address ${A.saved_address_id} after B's calls: ${JSON.stringify(mine)?.slice(0, 160)}`);
    expect(mine).toBeTruthy();
    expect(JSON.stringify(mine)).not.toContain('Hacked');

    const notifications = await (await a.get('/api/v1/notifications')).json();
    const note = (notifications.data ?? []).find((n: { id: string }) => n.id === A.notification_id);
    ev.note(`L5-3 check: A notification read_at after B's call: ${note?.read_at ?? 'null'}`);
    expect(note?.read_at ?? null).toBeNull();
});

test('L5-4 api: B cannot read A order or proofs, and lists show only B records', async () => {
    const b = await apiClient(fx.b.token);
    const A = fx.a.order;
    const B = fx.b.order;

    for (const url of [
        `/api/v1/orders/${A.number}`,
        `/api/v1/orders/${A.number}/payment-proofs/${A.proof_id}`,
        `/api/v1/orders/${B.number}/payment-proofs/${A.proof_id}`,
    ]) {
        const res = await ev.record(`L5-4 GET ${url} as B (api)`, await b.get(url));
        expect.soft(denied, url).toContain(res.status());
    }

    const list = await ev.record('L5-4 GET /api/v1/orders as B', await b.get('/api/v1/orders'));
    const text = await list.text();
    expect(text).toContain(B.number);
    expect(text).not.toContain(A.number);

    const notes = await ev.record('L5-4 GET /api/v1/notifications as B', await b.get('/api/v1/notifications'));
    expect(await notes.text()).not.toContain(A.notification_id);

    const own = await ev.record(`L5-4 GET /api/v1/orders/${B.number} as B`, await b.get(`/api/v1/orders/${B.number}`));
    expect(own.status()).toBe(200);
    const ownText = await own.text();
    expect(ownText, 'internal staff notes never reach the customer').not.toContain('L5-INTERNAL-NOTE');
    expect(ownText, 'unit cost never reaches the customer').not.toContain('111111');
});

test('L5-5 api: B cannot act on A order', async () => {
    const b = await apiClient(fx.b.token);
    const A = fx.a.order;
    const B = fx.b.order;
    const posts: Array<[string, Record<string, unknown> | undefined]> = [
        [`/api/v1/orders/${A.number}/retry-payment`, undefined],
        [`/api/v1/orders/${A.number}/sync-payment`, undefined],
        [`/api/v1/orders/${A.number}/confirm-received`, undefined],
        [`/api/v1/orders/${A.number}/cancel`, { reason: 'l5' }],
        [`/api/v1/orders/${A.number}/returns`, { reason: 'damaged', items: [{ order_item_id: A.item_ids[0], qty: 1 }] }],
        [`/api/v1/orders/${A.number}/shipments/${A.shipment_id}/track`, undefined],
        [`/api/v1/orders/${B.number}/shipments/${A.shipment_id}/track`, undefined],
    ];

    for (const [url, data] of posts) {
        const res = await ev.record(`L5-5 POST ${url} as B (api)`, await b.post(url, { data }));
        expect.soft(denied, url).toContain(res.status());
    }

    const proof = await ev.record(
        `L5-5 POST /api/v1/orders/${A.number}/payment-proof as B (api)`,
        await b.post(`/api/v1/orders/${A.number}/payment-proof`, {
            multipart: { proof: { name: 'x.png', mimeType: 'image/png', buffer: tinyPng } },
        }),
    );
    expect.soft(denied).toContain(proof.status());

    const a = await apiClient(fx.a.token);
    const body = await (await a.get(`/api/v1/orders/${A.number}`)).json();
    const order = body.data ?? body;
    ev.note(`L5-5 check: A order after B's calls: status=${order.status} payment=${order.payment_status}`);
    expect(order.status).toBe('new');
    expect(order.payment_status).toBe('pending');
});

test('L5-6 api: B cannot change A saved addresses, use them at checkout, or read A notifications', async () => {
    const b = await apiClient(fx.b.token);
    const A = fx.a.order;
    const calls: Array<['patch' | 'delete', string]> = [
        ['patch', `/api/v1/addresses/${A.saved_address_id}`],
        ['patch', `/api/v1/addresses/${A.saved_address_id}/default-shipping`],
        ['patch', `/api/v1/addresses/${A.saved_address_id}/default-billing`],
        ['delete', `/api/v1/addresses/${A.saved_address_id}`],
    ];

    for (const [method, url] of calls) {
        const res = await ev.record(
            `L5-6 ${method.toUpperCase()} ${url} as B (api)`,
            await b.fetch(url, { method, data: { first_name: 'Hacked', street_address: 'X' } }),
        );
        expect.soft(denied, url).toContain(res.status());
    }

    const saved = await ev.record(
        'L5-6 POST /api/v1/checkout/shipping-address/saved {address_id: A} as B',
        await b.post('/api/v1/checkout/shipping-address/saved', { data: { address_id: A.saved_address_id } }),
    );
    expect.soft(denied).toContain(saved.status());

    const read = await ev.record(
        `L5-6 POST /api/v1/notifications/${A.notification_id}/read as B`,
        await b.post(`/api/v1/notifications/${A.notification_id}/read`),
    );
    expect.soft(denied).toContain(read.status());

    const list = await ev.record('L5-6 GET /api/v1/addresses as B', await b.get('/api/v1/addresses'));
    expect(await list.text()).not.toContain(`Jl. Alamat Tersimpan A`);
});

test('L5-7 cart: B cannot change or remove a line of A cart (web and api)', async () => {
    const a = await apiClient(fx.a.token);
    const added = await ev.record(
        'L5-7 setup POST /api/v1/cart/items as A',
        await a.post('/api/v1/cart/items', { data: { product_id: fx.product.id, variant_id: fx.product.variant_id, quantity: 1 } }),
    );
    expect(added.status()).toBe(200);
    const cart = await added.json();
    const lineId: number = (cart.data?.lines ?? cart.data?.items ?? [])[0]?.id;
    ev.note(`L5-7 A cart line id ${lineId}`);
    expect(lineId).toBeTruthy();

    const b = await apiClient(fx.b.token);
    await b.post('/api/v1/cart/items', { data: { product_id: fx.product.id, variant_id: fx.product.variant_id, quantity: 1 } });

    const patch = await ev.record(`L5-7 PATCH /api/v1/cart/items/${lineId} as B`, await b.patch(`/api/v1/cart/items/${lineId}`, { data: { quantity: 5 } }));
    expect.soft([404, 422]).toContain(patch.status());
    const del = await ev.record(`L5-7 DELETE /api/v1/cart/items/${lineId} as B`, await b.delete(`/api/v1/cart/items/${lineId}`));
    expect.soft([404, 422]).toContain(del.status());

    const web = await webAs(fx.b.email);
    // B gets a web cart of its own, so the line lookup runs against B's cart.
    await ev.record(
        'L5-7 setup POST /cart as B (web)',
        await web.post('/cart', {
            form: { product_id: String(fx.product.id), variant_id: String(fx.product.variant_id), quantity: '1' },
            headers: { ...(await xsrf(web)), Referer: `${baseURL}/cart` },
        }),
    );
    const wpatch = await ev.record(
        `L5-7 PATCH /cart/${lineId} as B (web)`,
        await web.patch(`/cart/${lineId}`, { form: { quantity: '5' }, headers: await xsrf(web) }),
    );
    expect.soft(wpatch.status()).toBe(404);
    const wdel = await ev.record(`L5-7 DELETE /cart/${lineId} as B (web)`, await web.delete(`/cart/${lineId}`, { headers: await xsrf(web) }));
    expect.soft(wdel.status()).toBe(404);

    const after = await (await a.get('/api/v1/cart')).json();
    const line = (after.data?.lines ?? after.data?.items ?? []).find((l: { id: number }) => l.id === lineId);
    ev.note(`L5-7 check: A line after B's calls: ${JSON.stringify(line)?.slice(0, 120)}`);
    expect(line).toBeTruthy();
    expect(line.quantity).toBe(1);
});

test('L5-8 a web session cookie does not authenticate /api/v1, and a token does not authenticate the web', async () => {
    const web = await webAs(fx.b.email);
    const me = await ev.record('L5-8 GET /api/v1/auth/me with B web cookies only', await web.get('/api/v1/auth/me', { headers: { Accept: 'application/json' } }));
    expect(me.status()).toBe(401);

    const guest = await webSession(null);
    const account = await ev.record(
        'L5-8 GET /account/orders with B bearer token only',
        await guest.get('/account/orders', { headers: { Authorization: `Bearer ${fx.b.token}` } }),
    );
    expect(account.status()).toBe(302);
    expect(account.headers()['location']).toContain('/login');
});
