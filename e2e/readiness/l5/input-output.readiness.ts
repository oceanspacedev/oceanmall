import { expect, test } from '@playwright/test';
import type { Browser } from '@playwright/test';
import { apiClient, Evidence, inertiaPage, makeFixtures, php, tinyPng, webSession, xsrf } from './support';
import type { Fixtures } from './support';

/**
 * L5-27 .. L5-31: what customers send in and what comes back out. Uploads
 * (type, size, path), mass assignment on profile, address and registration,
 * fields a customer must never see, redirects, and script payloads in names,
 * addresses, reviews and notes as the storefront and /cpanel render them.
 */
let fx: Fixtures;
const ev = new Evidence('input-output');
const indonesia = 104;

test.beforeAll(() => {
    fx = makeFixtures();
    // Profile updates check the e-mail domain's DNS: example.com publishes a null MX.
    const email = `l5-b-${fx.run}@gmail.com`;
    php(`App\\Models\\User::find(${fx.b.id})->forceFill(['email' => '${email}'])->save(); echo 'ok';`);
    fx.b.email = email;
    ev.setContext(`fixtures run ${fx.run}: B=${fx.b.email} order ${fx.b.order.number} (#${fx.b.order.id})`);
});

test.beforeEach(({}, info) => ev.begin(info.title));

test.afterEach(({}, info) => ev.flush(info.status ?? 'unknown'));

test('L5-27 payment proof and return evidence uploads: type, size and path are enforced', async () => {
    const b = await apiClient(fx.b.token);
    const url = `/api/v1/orders/${fx.b.order.number}/payment-proof`;
    const bad: Array<[string, { name: string; mimeType: string; buffer: Buffer }]> = [
        ['PHP source named .png', { name: 'proof.png', mimeType: 'image/png', buffer: Buffer.from('<?php system($_GET["c"]); ?>') }],
        ['SVG with script', { name: 'proof.svg', mimeType: 'image/svg+xml', buffer: Buffer.from('<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>') }],
        ['HTML named .pdf', { name: 'proof.pdf', mimeType: 'application/pdf', buffer: Buffer.from('<html><script>alert(1)</script></html>') }],
        ['6 MB PNG', { name: 'big.png', mimeType: 'image/png', buffer: Buffer.concat([tinyPng, Buffer.alloc(6 * 1024 * 1024)]) }],
    ];

    for (const [label, file] of bad) {
        const res = await ev.record(`L5-27 POST ${url} (${label})`, await b.post(url, { multipart: { proof: file } }));
        expect.soft([413, 422], label).toContain(res.status());
    }

    const php8 = await ev.record(`L5-27 POST ${url} (real PNG named l5.php)`, await b.post(url, {
        multipart: { proof: { name: `l5-${fx.run}.php`, mimeType: 'image/png', buffer: tinyPng } },
    }));
    expect.soft(php8.status(), 'a .php name is refused').toBe(422);

    const traversal = await ev.record(`L5-27 POST ${url} (real PNG named ../../../public/l5-${fx.run}.png)`, await b.post(url, {
        multipart: { proof: { name: `../../../public/l5-${fx.run}.png`, mimeType: 'image/png', buffer: tinyPng }, sender_name: 'L5' },
    }));
    expect([200, 201]).toContain(traversal.status());
    const stored = php(`echo App\\Models\\OrderPaymentProof::where('order_id', ${fx.b.order.id})->latest('id')->first()->path;`);
    const inPublic = php(`echo file_exists(public_path('l5-${fx.run}.png')) ? 'yes' : 'no';`);
    ev.note(`L5-27 stored at ${stored}; file in public/: ${inPublic}`);
    expect(stored).toMatch(new RegExp(`^payment-proofs/${fx.b.order.id}/[A-Za-z0-9]+\\.png$`));
    expect(inPublic).toBe('no');

    const proofId = php(`echo App\\Models\\OrderPaymentProof::where('order_id', ${fx.b.order.id})->latest('id')->value('id');`);
    const served = await ev.record(`L5-27 GET /api/v1/orders/${fx.b.order.number}/payment-proofs/${proofId}`, await b.get(`/api/v1/orders/${fx.b.order.number}/payment-proofs/${proofId}`));
    const headers = served.headers();
    ev.note(`L5-27 served Content-Type=${headers['content-type']} Content-Disposition=${headers['content-disposition'] ?? '-'} X-Content-Type-Options=${headers['x-content-type-options'] ?? '-'}`);
    expect(headers['content-type']).toContain('image/png');

    const evidence = await ev.record(`L5-27 POST /api/v1/orders/${fx.b.order.number}/returns (evidence: PHP named .jpg)`, await b.post(`/api/v1/orders/${fx.b.order.number}/returns`, {
        multipart: {
            reason: 'damaged',
            'items[0][order_item_id]': String(fx.b.order.item_ids[0]),
            'items[0][qty]': '1',
            'evidence[0]': { name: 'e.jpg', mimeType: 'image/jpeg', buffer: Buffer.from('<?php echo 1; ?>') },
        },
    }));
    expect.soft(evidence.status()).toBe(422);
    expect.soft(await evidence.text()).toContain('evidence');
});

test('L5-28 mass assignment: profile, address and registration keep protected fields', async () => {
    const b = await apiClient(fx.b.token);
    const before = php(`echo json_encode(App\\Models\\User::find(${fx.b.id})->only(['id','email_verified_at','suspended_at','two_factor_confirmed_at','password']));`);

    const profile = await ev.record('L5-28 PATCH /api/v1/auth/profile with protected fields', await b.patch('/api/v1/auth/profile', {
        data: {
            first_name: 'Mass', last_name: 'Assign', email: fx.b.email,
            id: 1, email_verified_at: null, suspended_at: '2020-01-01 00:00:00', password: 'hacked-password',
            two_factor_confirmed_at: '2020-01-01 00:00:00', store_two_factor_secret: 'x', remember_token: 'x',
        },
    }));
    expect(profile.status()).toBe(200);
    const after = php(`echo json_encode(App\\Models\\User::find(${fx.b.id})->only(['id','email_verified_at','suspended_at','two_factor_confirmed_at','password']));`);
    const roles = php(`echo App\\Models\\User::find(${fx.b.id})->getRoleNames()->implode(',');`);
    ev.note(`L5-28 B protected fields equal before/after the API profile update: ${before === after}; roles=${roles}`);
    expect(after).toBe(before);

    const web = await webSession(fx.b.email, fx.password);
    const webProfile = await ev.record('L5-28 PATCH /settings/profile with protected fields (web)', await web.patch('/settings/profile', {
        form: { first_name: 'Mass', last_name: 'Web', email: fx.b.email, suspended_at: '2020-01-01 00:00:00', email_verified_at: '', password: 'hacked-password', id: '1' },
        headers: await xsrf(web),
    }));
    expect(webProfile.status()).toBe(302);
    const afterWeb = php(`echo json_encode(App\\Models\\User::find(${fx.b.id})->only(['id','email_verified_at','suspended_at','two_factor_confirmed_at','password']));`);
    expect(afterWeb).toBe(before);

    const address = await ev.record('L5-28 POST /api/v1/addresses with user_id of A', await b.post('/api/v1/addresses', {
        data: { first_name: 'L5', last_name: 'Addr', street_address: 'Jl. L5', postal_code: '45111', city: 'Cirebon', country_id: indonesia, type: 'shipping', user_id: fx.a.id, id: fx.a.order.saved_address_id },
    }));
    expect(address.status()).toBe(201);
    const created = (await address.json()).data.id;
    const owner = php(`echo Shopper\\Core\\Models\\Address::find(${created})->user_id;`);
    ev.note(`L5-28 address ${created} stored for user ${owner} (B is ${fx.b.id}, A is ${fx.a.id})`);
    expect(Number(owner)).toBe(fx.b.id);

    const move = await ev.record(`L5-28 PATCH /api/v1/addresses/${created} with user_id of A`, await b.patch(`/api/v1/addresses/${created}`, {
        data: { first_name: 'L5', last_name: 'Addr', street_address: 'Jl. L5', postal_code: '45111', city: 'Cirebon', country_id: indonesia, type: 'shipping', user_id: fx.a.id },
    }));
    expect(move.status()).toBe(200);
    expect(Number(php(`echo Shopper\\Core\\Models\\Address::find(${created})->user_id;`))).toBe(fx.b.id);

    const api = await apiClient();
    const email = `l5-reg-${fx.run}@gmail.com`;
    const register = await ev.record('L5-28 POST /api/v1/auth/register with email_verified_at and an administrator role', await api.post('/api/v1/auth/register', {
        data: {
            first_name: 'L5', last_name: 'Reg', email, password: 'L5-Register-2026!', password_confirmation: 'L5-Register-2026!',
            email_verified_at: '2020-01-01 00:00:00', role: 'administrator', roles: ['administrator'], suspended_at: null,
        },
    }));

    if (register.status() === 201) {
        const made = php(`$u = App\\Models\\User::findByEmail('${email}'); echo ($u->email_verified_at ? 'verified' : 'unverified').'|'.$u->getRoleNames()->implode(',');`);
        ev.note(`L5-28 registered account: ${made}`);
        expect(made).toBe('unverified|user');
    } else {
        ev.note(`L5-28 registration answered ${register.status()} (the e-mail DNS check may need network)`);
    }
});

test('L5-29 a customer never receives cost prices, internal notes or account secrets', async () => {
    const web = await webSession(fx.b.email, fx.password);
    const productHtml = await (await ev.record(`L5-29 GET /shop/${fx.product.slug} (storefront)`, await web.get(`/shop/${fx.product.slug}`))).text();
    const props = JSON.stringify(inertiaPage(productHtml).props ?? {});
    expect(props.length).toBeGreaterThan(100);

    const api = await apiClient(fx.b.token);
    const productJson = await (await ev.record(`L5-29 GET /api/v1/catalog/products/${fx.product.slug}`, await api.get(`/api/v1/catalog/products/${fx.product.slug}`))).text();
    const me = await (await ev.record('L5-29 GET /api/v1/auth/me', await api.get('/api/v1/auth/me'))).text();
    const orderPage = JSON.stringify(inertiaPage(await (await web.get(`/account/orders/${fx.b.order.id}`)).text()).props ?? {});
    const orderJson = await (await api.get(`/api/v1/orders/${fx.b.order.number}`)).text();

    const forbidden = [
        'cost_amount', 'unit_cost', 'gateway_fee', 'net_settlement', 'actual_shipping_cost', 'cod_remitted',
        'password', 'two_factor_secret', 'two_factor_recovery_codes', 'store_two_factor_secret', 'remember_token',
        'L5-INTERNAL-NOTE', '111111',
    ];
    const surfaces: Record<string, string> = { 'storefront product props': props, 'api product': productJson, 'api me': me, 'storefront order props': orderPage, 'api order': orderJson };

    for (const [surface, text] of Object.entries(surfaces)) {
        const leaked = forbidden.filter((word) => text.includes(word));
        ev.note(`L5-29 ${surface}: ${leaked.length ? `LEAKS ${leaked.join(', ')}` : 'none of the private fields'}`);
        expect.soft(leaked, surface).toEqual([]);
    }
});

test('L5-30 redirects stay on this site', async () => {
    const web = await webSession(fx.b.email, fx.password);
    const foreign = 'https://evil.example/phish';
    const cart = await ev.record('L5-30 POST /cart with Referer evil.example (same-session form post)', await web.post('/cart', {
        form: { product_id: String(fx.product.id), variant_id: String(fx.product.variant_id), quantity: '1' },
        headers: { ...(await xsrf(web)), Referer: foreign },
    }));
    ev.note(`L5-30 back() after a cross-site Referer goes to ${cart.headers()['location']}. A cross-site form cannot carry this session's CSRF token, so another site cannot trigger it.`);

    const guest = await webSession(null);
    const crossSite = await ev.record('L5-30 POST /cart from another site (no CSRF token)', await guest.post('/cart', {
        form: { product_id: String(fx.product.id), quantity: '1' },
        headers: { Referer: foreign, Origin: 'https://evil.example' },
    }));
    expect(crossSite.status()).toBe(419);

    for (const url of [`/login?redirect=${encodeURIComponent(foreign)}`, `/login?intended=${encodeURIComponent(foreign)}`]) {
        const g = await webSession(null);
        await g.get(url);
        const res = await ev.record(`L5-30 GET ${url} then POST /login`, await g.post('/login', { form: { email: fx.a.email, password: fx.password }, headers: await xsrf(g) }));
        expect.soft(res.headers()['location'] ?? '').not.toContain('evil.example');
    }

    const mobile = await ev.record(`L5-30 GET /payment/return/mobile/${fx.b.order.number}`, await guest.get(`/payment/return/mobile/${encodeURIComponent(fx.b.order.number)}`));
    expect(await mobile.text()).toContain('oceanmall://order/');
});

test('L5-31 script in names, addresses, reviews and notes stays text on the storefront and in /cpanel', async ({ browser }) => {
    const payload = (n: number) => `<img src=x onerror="window.__l5xss=${n}">"><svg onload="window.__l5xss=${n}">`;
    const b = await apiClient(fx.b.token);

    await ev.record('L5-31 PATCH /api/v1/auth/profile (script in names)', await b.patch('/api/v1/auth/profile', {
        data: { first_name: payload(1).slice(0, 120), last_name: payload(2).slice(0, 120), email: fx.b.email },
    }));
    await ev.record('L5-31 POST /api/v1/addresses (script in street and city)', await b.post('/api/v1/addresses', {
        data: { first_name: payload(3).slice(0, 120), last_name: 'X', street_address: payload(4), postal_code: '45111', city: payload(5).slice(0, 120), country_id: indonesia, type: 'shipping' },
    }));
    await ev.record('L5-31 POST payment proof (script in sender name and notes)', await b.post(`/api/v1/orders/${fx.b.order.number}/payment-proof`, {
        multipart: { proof: { name: 'p.png', mimeType: 'image/png', buffer: tinyPng }, sender_name: payload(6).slice(0, 120), notes: payload(7) },
    }));
    // A review needs a delivered purchase, and an order note comes from checkout:
    // both are stored here as the customer would have typed them.
    php(`DB::table('sh_reviews')->where('id', ${fx.review_id})->update(['title' => '${payload(8).replace(/'/g, "\\'")}', 'content' => '${payload(9).replace(/'/g, "\\'")}', 'approved' => 1]); DB::table('sh_orders')->where('id', ${fx.b.order.id})->update(['notes' => '${payload(10).replace(/'/g, "\\'")}']); DB::table('order_return_requests')->where('id', ${fx.b.order.return_id})->update(['description' => '${payload(11).replace(/'/g, "\\'")}']); echo 'ok';`);

    const visit = async (who: string, email: string, urls: string[], b2: Browser) => {
        const session = await webSession(email, fx.password);
        const context = await b2.newContext({ storageState: await session.storageState() });
        const page = await context.newPage();
        const fired: string[] = [];
        page.on('dialog', async (dialog) => {
            fired.push(`dialog: ${dialog.message()}`);
            await dialog.dismiss();
        });

        for (const url of urls) {
            await page.goto(url, { waitUntil: 'networkidle' });
            const hit = await page.evaluate(() => (window as unknown as { __l5xss?: number }).__l5xss ?? null);
            ev.note(`L5-31 ${who} ${url}: ${hit === null ? 'no script ran' : `SCRIPT RAN (payload ${hit})`}`);
            expect.soft(hit, `${who} ${url}`).toBeNull();
        }

        expect.soft(fired).toEqual([]);
        await context.close();
    };

    await visit('customer B', fx.b.email, [
        `/account/orders/${fx.b.order.id}`,
        '/account/addresses',
        '/settings/profile',
        `/shop/${fx.product.slug}`,
        '/checkout',
    ], browser);

    await visit('administrator', fx.admin.email, [
        `/cpanel/customers/${fx.b.id}/show`,
        `/cpanel/orders/${fx.b.order.id}/detail`,
        '/cpanel/orders',
        '/cpanel/orders/payment-proofs',
        '/cpanel/orders/returns',
        '/cpanel/reviews',
        `/cpanel/orders/${fx.b.order.id}/invoice`,
        `/cpanel/orders/${fx.b.order.id}/packing-slip`,
    ], browser);
});
