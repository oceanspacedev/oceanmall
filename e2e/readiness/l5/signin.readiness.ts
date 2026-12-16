import { expect, test } from '@playwright/test';
import { apiClient, Evidence, inertiaPage, makeFixtures, php, totp, webSession, xsrf } from './support';
import type { Fixtures } from './support';

/**
 * L5-19 .. L5-26: sign-in as the code has it today (owner policy, tested not
 * changed): login rate limits, the API two-step code, token revocation and
 * expiry, sessions, password reset, e-mail verification and account deletion.
 * The /api/v1/auth/login limiter is per IP (10 a minute), so the tests that
 * spend it wait for the window to pass.
 */
let fx: Fixtures;
const ev = new Evidence('signin');
const minute = () => new Promise((resolve) => setTimeout(resolve, 61_000));

test.beforeAll(() => {
    fx = makeFixtures();
    ev.setContext(`fixtures run ${fx.run}`);
});

test.beforeEach(({}, info) => ev.begin(info.title));

test.afterEach(({}, info) => ev.flush(info.status ?? 'unknown'));

test('L5-19 web login is throttled per e-mail and IP', async () => {
    const web = await webSession(null);
    const statuses: number[] = [];

    for (let i = 1; i <= 61; i++) {
        const res = await web.post('/login', { form: { email: fx.b.email, password: `wrong-${i}` }, headers: await xsrf(web) });
        statuses.push(res.status());

        if (res.status() === 429) {
            await ev.record(`L5-19 POST /login wrong password, attempt ${i}`, res);
            break;
        }
    }

    const limit = statuses.indexOf(429) + 1;
    ev.note(`L5-19 first 429 at attempt ${limit} (local env allows 60 a minute; production 5, see L5-34)`);
    expect(limit).toBeGreaterThan(0);

    // The right password is refused too while throttled.
    const right = await ev.record('L5-19 POST /login right password while throttled', await web.post('/login', {
        form: { email: fx.b.email, password: fx.password },
        headers: await xsrf(web),
    }));
    expect(right.status()).toBe(429);
});

test('L5-21 API login of a two-step account needs a valid code; wrong codes lock the account', async () => {
    const api = await apiClient();
    const email = fx.customer2fa.email;
    const login = (code?: string) => api.post('/api/v1/auth/login', { data: { email, password: fx.password, ...(code !== undefined ? { code } : {}) } });

    const none = await ev.record('L5-21 POST /api/v1/auth/login without code', await login(''));
    expect(none.status()).toBe(422);
    expect((await none.json()).two_factor_required).toBe(true);

    const recovery = await ev.record('L5-21 POST /api/v1/auth/login with a recovery code', await login(fx.recovery_code));
    expect(recovery.status()).toBe(200);
    const reuse = await ev.record('L5-21 POST /api/v1/auth/login with the same recovery code again', await login(fx.recovery_code));
    expect(reuse.status()).toBe(422);

    const good = await ev.record('L5-21 POST /api/v1/auth/login with the current authenticator code', await login(totp(fx.totp_secret)));
    expect(good.status()).toBe(200);

    const codes: number[] = [];

    for (let i = 1; i <= 6; i++) {
        const res = await login(i % 2 ? '000000' : '999999');
        codes.push(res.status());

        if (i >= 5) {
            await ev.record(`L5-21 POST /api/v1/auth/login wrong code, attempt ${i}`, res);
        }
    }

    ev.note(`L5-21 wrong-code statuses: ${codes.join(', ')}`);
    expect(codes.slice(0, 5)).toEqual([422, 422, 422, 422, 422]);
    expect(codes[5]).toBe(429);
});

test('L5-22 tokens: one device, revocation on password change and logout, expiry after 90 days', async () => {
    await minute();
    const api = await apiClient();
    const signIn = async (email: string, password = fx.password) => (await (await api.post('/api/v1/auth/login', { data: { email, password } })).json()).token as string;
    const me = async (token: string, label: string) => (await ev.record(label, await (await apiClient(token)).get('/api/v1/auth/me'))).status();

    // One device per account: a second login ends the first token.
    const first = await signIn(fx.b.email);
    const second = await signIn(fx.b.email);
    expect(await me(first, 'L5-22 GET /auth/me with the first token after a second login')).toBe(401);
    expect(await me(second, 'L5-22 GET /auth/me with the second token')).toBe(200);
    expect(await me(fx.b.token, 'L5-22 GET /auth/me with the fixture token after login')).toBe(401);

    // API password change keeps the calling token and ends the others.
    const other = php(`echo App\\Models\\User::find(${fx.b.id})->createToken('tablet')->plainTextToken;`);
    const change = await ev.record('L5-22 PUT /api/v1/auth/password', await (await apiClient(second)).put('/api/v1/auth/password', {
        data: { current_password: fx.password, password: 'L5-Changed-Pass-2026!', password_confirmation: 'L5-Changed-Pass-2026!' },
    }));
    expect(change.status()).toBe(200);
    expect(await me(second, 'L5-22 GET /auth/me with the token that changed the password')).toBe(200);
    expect(await me(other, 'L5-22 GET /auth/me with another token after the API password change')).toBe(401);

    // A web password change ends every token and the other web sessions.
    const tokenA = fx.a.token;
    const web1 = await webSession(fx.a.email, fx.password);
    const web2 = await webSession(fx.a.email, fx.password);
    // As a browser does, each session loads a page after signing in.
    await web1.get('/account/orders');
    await web2.get('/account/orders');
    const webChange = await ev.record('L5-22 PUT /settings/password (web)', await web1.put('/settings/password', {
        form: { current_password: fx.password, password: 'L5-Changed-Pass-2026!', password_confirmation: 'L5-Changed-Pass-2026!' },
        headers: await xsrf(web1),
    }));
    expect(webChange.status()).toBe(302);
    expect(await me(tokenA, 'L5-22 GET /auth/me with A token after the web password change')).toBe(401);
    const stale = await ev.record('L5-22 GET /account/orders from the other web session', await web2.get('/account/orders'));
    expect(stale.status()).toBe(302);
    const kept = await ev.record('L5-22 GET /account/orders from the session that changed it', await web1.get('/account/orders'));
    expect(kept.status()).toBe(200);

    // Logout deletes the token.
    const out = await ev.record('L5-22 POST /api/v1/auth/logout', await (await apiClient(second)).post('/api/v1/auth/logout'));
    expect(out.status()).toBe(200);
    expect(await me(second, 'L5-22 GET /auth/me after logout')).toBe(401);

    // A token older than sanctum.expiration (90 days) is refused.
    const old = php(`$t = App\\Models\\User::find(${fx.unverified.id})->createToken('mobile'); $t->accessToken->forceFill(['created_at' => now()->subDays(91)])->save(); echo $t->plainTextToken;`);
    expect(await me(old, 'L5-22 GET /auth/me with a 91-day-old token')).toBe(401);
    const fresh = php(`echo App\\Models\\User::find(${fx.unverified.id})->createToken('mobile')->plainTextToken;`);
    expect(await me(fresh, 'L5-22 control GET /auth/me with a new token of the same account')).toBe(200);
});

test('L5-20 API login is throttled per IP', async () => {
    await minute();
    const api = await apiClient();
    const statuses: number[] = [];

    for (let i = 1; i <= 11; i++) {
        const res = await api.post('/api/v1/auth/login', { data: { email: `nobody-${i}-${fx.run}@example.com`, password: 'x' } });
        statuses.push(res.status());

        if (i >= 10) {
            await ev.record(`L5-20 POST /api/v1/auth/login attempt ${i}`, res);
        }
    }

    ev.note(`L5-20 statuses: ${statuses.join(', ')}`);
    expect(statuses.slice(0, 10).every((s) => s === 422)).toBe(true);
    expect(statuses[10]).toBe(429);
});

test('L5-23 web sessions: a new session id at login, none survives logout', async () => {
    const web = await webSession(null);
    const sessionCookie = async () => (await web.storageState()).cookies.find((c) => /session/i.test(c.name))?.value ?? '';
    const before = await sessionCookie();
    const login = await ev.record('L5-23 POST /login', await web.post('/login', {
        form: { email: fx.manager.email, password: fx.password },
        headers: await xsrf(web),
    }));
    expect(login.status()).toBe(302);
    const after = await sessionCookie();
    ev.note(`L5-23 session cookie changed at login: ${before !== after}`);
    expect(after).not.toBe(before);

    const state = await web.storageState();
    const logout = await ev.record('L5-23 POST /logout', await web.post('/logout', { headers: await xsrf(web) }));
    expect(logout.status()).toBe(302);

    // Replaying the cookies from before logout opens nothing.
    const replay = await (await import('@playwright/test')).request.newContext({ baseURL: process.env.QA_BASE_URL || 'http://127.0.0.1:8150', maxRedirects: 0, storageState: state });
    const res = await ev.record('L5-23 GET /cpanel/dashboard with the cookies from before logout', await replay.get('/cpanel/dashboard'));
    expect(res.status()).toBe(302);
});

test('L5-24 password reset: no account enumeration, single-use token, sessions and tokens end', async () => {
    const web = await webSession(null);
    const known = await ev.record('L5-24 POST /forgot-password known e-mail', await web.post('/forgot-password', {
        form: { email: fx.unverified.email },
        headers: await xsrf(web),
    }));
    const unknown = await ev.record('L5-24 POST /forgot-password unknown e-mail', await web.post('/forgot-password', {
        form: { email: `nobody-${fx.run}@example.com` },
        headers: await xsrf(web),
    }));
    // What the page then shows: Inertia's data-page props (status and errors).
    const shown = async () => {
        const html = await (await web.get('/forgot-password')).text();
        const page = inertiaPage(html);

        return JSON.stringify({ status: page.props?.status ?? null, errors: page.props?.errors ?? {} });
    };
    await web.post('/forgot-password', { form: { email: fx.unverified.email }, headers: await xsrf(web) });
    const knownShown = await shown();
    await web.post('/forgot-password', { form: { email: `nobody-${fx.run}@example.com` }, headers: await xsrf(web) });
    const unknownShown = await shown();
    ev.note(`L5-24 web forgot-password: ${known.status()}/${unknown.status()}; page after known e-mail ${knownShown}; after unknown ${unknownShown}`);
    expect.soft(unknownShown, 'the page answers the same for an unknown e-mail').toBe(knownShown);

    const api = await apiClient();
    const apiKnown = await ev.record('L5-24 POST /api/v1/auth/forgot-password known e-mail', await api.post('/api/v1/auth/forgot-password', { data: { email: fx.unverified.email } }));
    const apiUnknown = await ev.record('L5-24 POST /api/v1/auth/forgot-password unknown e-mail', await api.post('/api/v1/auth/forgot-password', { data: { email: `nobody-${fx.run}@example.com` } }));
    expect(apiKnown.status()).toBe(apiUnknown.status());
    expect(await apiKnown.text()).toBe(await apiUnknown.text());

    const token = php(`echo Illuminate\\Support\\Facades\\Password::createToken(App\\Models\\User::find(${fx.unverified.id}));`);
    const existing = php(`echo App\\Models\\User::find(${fx.unverified.id})->createToken('mobile')->plainTextToken;`);
    const reset = { token, email: fx.unverified.email, password: 'L5-Reset-Pass-2026!', password_confirmation: 'L5-Reset-Pass-2026!' };
    const first = await ev.record('L5-24 POST /api/v1/auth/reset-password', await api.post('/api/v1/auth/reset-password', { data: reset }));
    expect(first.status()).toBe(200);
    const again = await ev.record('L5-24 POST /api/v1/auth/reset-password with the same token', await api.post('/api/v1/auth/reset-password', { data: reset }));
    expect(again.status()).toBe(422);
    const me = await ev.record('L5-24 GET /auth/me with a token from before the reset', await (await apiClient(existing)).get('/api/v1/auth/me'));
    expect(me.status()).toBe(401);
    const forged = await ev.record('L5-24 POST /api/v1/auth/reset-password with a made-up token', await api.post('/api/v1/auth/reset-password', {
        data: { ...reset, token: 'f'.repeat(64), email: fx.b.email },
    }));
    expect(forged.status()).toBe(422);
});

test('L5-25 e-mail verification gates checkout and order actions; verify links cannot be forged', async () => {
    const id = php(`$u = App\\Models\\User::create(['first_name' => 'L5U', 'last_name' => 'N', 'email' => 'l5-unv2-${fx.run}@example.com', 'password' => '${fx.password}']); $u->assignRole('user'); echo $u->id;`);
    const email = `l5-unv2-${fx.run}@example.com`;
    const web = await webSession(email, fx.password);

    for (const url of ['/checkout', '/account/orders', '/settings/security']) {
        const res = await ev.record(`L5-25 GET ${url} as unverified (web)`, await web.get(url));
        expect.soft(res.status(), url).toBe(302);
        expect.soft(res.headers()['location'] ?? '', url).toContain('/email/verify');
    }

    const token = php(`echo App\\Models\\User::find(${id})->createToken('mobile')->plainTextToken;`);
    const api = await apiClient(token);
    const place = await ev.record('L5-25 POST /api/v1/checkout/place-order as unverified', await api.post('/api/v1/checkout/place-order', { data: {} }));
    expect.soft(place.status()).toBe(403);
    const review = await ev.record('L5-25 POST /api/v1/catalog/products/{slug}/reviews as unverified', await api.post(`/api/v1/catalog/products/${fx.product.slug}/reviews`, { data: { rating: 5 } }));
    expect.soft(review.status()).toBe(403);

    const hash = php(`echo sha1('${email}');`);
    const guest = await webSession(null);

    for (const url of [`/email/verify/${id}/${hash}`, `/email/verify/${id}/${hash}?expires=9999999999&signature=${'0'.repeat(64)}`]) {
        const res = await ev.record(`L5-25 GET ${url.replace(/signature=\w+/, 'signature=<forged>')} as guest`, await guest.get(url));
        expect.soft(res.status()).toBe(403);
    }

    // A real signed link for one account, opened while signed in as another.
    const signed = php(`echo Illuminate\\Support\\Facades\\URL::temporarySignedRoute('verification.verify', now()->addMinutes(30), ['id' => ${id}, 'hash' => sha1('${email}')], false);`);
    const other = await webSession(fx.manager.email, fx.password);
    const cross = await ev.record('L5-25 GET a valid verify link of another account while signed in', await other.get(signed));
    expect.soft(cross.status()).toBe(403);
    const still = php(`echo App\\Models\\User::find(${id})->hasVerifiedEmail() ? 'verified' : 'unverified';`);
    ev.note(`L5-25 account after the cross-account click: ${still}`);
    expect(still).toBe('unverified');
});

test('L5-26 account deletion needs the password and ends access', async () => {
    const token = php(`echo App\\Models\\User::find(${fx.customer2fa.id})->createToken('mobile')->plainTextToken;`);
    const api = await apiClient(token);
    const wrong = await ev.record('L5-26 DELETE /api/v1/auth/me with a wrong password', await api.delete('/api/v1/auth/me', { data: { password: 'nope' } }));
    expect(wrong.status()).toBe(422);
    const right = await ev.record('L5-26 DELETE /api/v1/auth/me with the password', await api.delete('/api/v1/auth/me', { data: { password: fx.password } }));
    expect(right.status()).toBe(200);
    const me = await ev.record('L5-26 GET /auth/me after deletion', await api.get('/api/v1/auth/me'));
    expect(me.status()).toBe(401);
    const login = await ev.record('L5-26 POST /login with the deleted account', await (async () => {
        const web = await webSession(null);

        return web.post('/login', { form: { email: fx.customer2fa.email, password: fx.password }, headers: await xsrf(web) });
    })());
    expect(login.headers()['location'] ?? '').not.toContain('/dashboard');
    const row = php(`$u = App\\Models\\User::withoutGlobalScopes()->find(${fx.customer2fa.id}); echo $u ? $u->email : 'deleted';`);
    ev.note(`L5-26 stored account after deletion: ${row}`);
});
