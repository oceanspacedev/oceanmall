import { execFileSync } from 'node:child_process';
import { createHmac } from 'node:crypto';
import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { request } from '@playwright/test';
import type { APIRequestContext, APIResponse } from '@playwright/test';

export const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../..');
export const baseURL = process.env.QA_BASE_URL || 'http://127.0.0.1:8150';

export interface OrderFixture {
    payment_reference: string;
    qris_reference: string;
    id: number;
    number: string;
    item_ids: number[];
    shipment_id: number;
    proof_id: number;
    proof_path: string;
    return_id: number;
    evidence_path: string;
    notification_id: string;
    saved_address_id: number;
}

export interface Customer {
    id: number;
    email: string;
    token: string;
    order: OrderFixture;
}

export interface Fixtures {
    run: string;
    password: string;
    totp_secret: string;
    recovery_code: string;
    admin: { email: string };
    a: Customer;
    b: Customer;
    unverified: { id: number; email: string; token: string };
    manager: { id: number; email: string };
    staff2fa: { id: number; email: string };
    staffdemote: { id: number; email: string };
    customer2fa: { id: number; email: string };
    product: { id: number; slug: string; variant_id: number };
    review_id: number;
}

/** Fresh accounts and records for one run (scripts/qa/l5-fixtures.php). */
export function makeFixtures(): Fixtures {
    const out = execFileSync('php', ['scripts/qa/l5-fixtures.php'], { cwd: root, encoding: 'utf8' });

    return JSON.parse(out) as Fixtures;
}

/** Runs a PHP expression in this checkout (artisan tinker) and returns its echo. */
export function php(code: string): string {
    return execFileSync('php', ['artisan', 'tinker', '--execute', code], { cwd: root, encoding: 'utf8' }).trim();
}

/** HMAC-SHA256 of a raw body with this checkout's Komerce callback secret; the secret stays in PHP. */
export function signKomerce(rawBody: string): string {
    const b64 = Buffer.from(rawBody, 'utf8').toString('base64');

    return php(`echo hash_hmac('sha256', base64_decode('${b64}'), (string) config('komerce.webhook_secret'));`);
}

/**
 * One line per request: what was sent, by whom, and what came back. Lines are
 * kept per test and written into `evidence/<name>.txt` after each test, under
 * that test's own heading, so a rerun of one test replaces only its section.
 */
export class Evidence {
    private lines: string[] = [];

    private title = '';

    constructor(private readonly name: string) {}

    private context = '';

    /** A line repeated at the top of every section, such as the fixture run id. */
    setContext(text: string): void {
        this.context = text;
    }

    begin(title: string): void {
        this.title = title;
        this.lines = this.context ? [this.context] : [];
    }

    note(text: string): void {
        this.lines.push(text);
    }

    async record(label: string, res: APIResponse, extra = ''): Promise<APIResponse> {
        const location = res.headers()['location'];
        let body = '';

        try {
            const type = res.headers()['content-type'] ?? '';

            // Bearer tokens of the fixture accounts never reach the evidence files.
            body = /text|json|html|xml/.test(type) || type === ''
                ? (await res.text()).replace(/\d+\|[A-Za-z0-9]{40,}/g, '<token>').replace(/\s+/g, ' ').slice(0, 160)
                : `<${type} ${(await res.body()).length} bytes>`;
        } catch {
            body = '<no body>';
        }

        this.lines.push(
            `${label} -> ${res.status()}${location ? ` Location: ${location}` : ''}${extra ? ` | ${extra}` : ''} | ${body}`,
        );

        return res;
    }

    flush(status: string): void {
        const dir = path.join(root, 'docs/production-readiness/lanes/l5/evidence');
        const file = path.join(dir, `${this.name}.txt`);
        mkdirSync(dir, { recursive: true });

        const sections = new Map<string, string>();

        if (existsSync(file)) {
            for (const chunk of readFileSync(file, 'utf8').split(/^(?=## )/m)) {
                const heading = chunk.split('\n', 1)[0];

                if (heading.startsWith('## ')) {
                    sections.set(heading.slice(3).replace(/ \[.*\]$/, ''), chunk.trimEnd());
                }
            }
        }

        sections.set(
            this.title,
            [`## ${this.title} [${status} ${new Date().toISOString()} ${baseURL}]`, ...this.lines].join('\n'),
        );

        const ordered = [...sections.keys()].sort((x, y) => x.localeCompare(y, 'en', { numeric: true }));
        writeFileSync(file, `${ordered.map((key) => sections.get(key)).join('\n\n')}\n`);
    }
}

export async function xsrf(ctx: APIRequestContext): Promise<Record<string, string>> {
    const state = await ctx.storageState();
    const cookie = state.cookies.find((c) => c.name === 'XSRF-TOKEN');

    return cookie ? { 'X-XSRF-TOKEN': decodeURIComponent(cookie.value) } : {};
}

/** A browser-like web session, signed in through the storefront /login form. */
export async function webSession(email: string | null, password = 'password123'): Promise<APIRequestContext> {
    const ctx = await request.newContext({ baseURL, maxRedirects: 0 });
    await ctx.get('/login');

    if (email !== null) {
        const res = await ctx.post('/login', { form: { email, password }, headers: await xsrf(ctx) });

        if (res.status() !== 302 || (res.headers()['location'] ?? '').endsWith('/login')) {
            throw new Error(`login failed for ${email}: ${res.status()} ${res.headers()['location'] ?? ''}`);
        }
    }

    return ctx;
}

export async function apiClient(token?: string): Promise<APIRequestContext> {
    return request.newContext({
        baseURL,
        maxRedirects: 0,
        extraHTTPHeaders: {
            Accept: 'application/json',
            ...(token ? { Authorization: `Bearer ${token}` } : {}),
        },
    });
}

function base32(secret: string): Buffer {
    const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    let bits = '';

    for (const char of secret.replace(/=+$/, '').toUpperCase()) {
        bits += alphabet.indexOf(char).toString(2).padStart(5, '0');
    }

    const bytes: number[] = [];

    for (let i = 0; i + 8 <= bits.length; i += 8) {
        bytes.push(parseInt(bits.slice(i, i + 8), 2));
    }

    return Buffer.from(bytes);
}

/** RFC 6238 code (SHA-1, 30 s, 6 digits), as authenticator apps compute it. */
export function totp(secret: string, at = Date.now()): string {
    const counter = Buffer.alloc(8);
    counter.writeBigUInt64BE(BigInt(Math.floor(at / 30_000)));
    const hmac = createHmac('sha1', base32(secret)).update(counter).digest();
    const offset = hmac[hmac.length - 1] & 0xf;

    return ((hmac.readUInt32BE(offset) & 0x7fffffff) % 1_000_000).toString().padStart(6, '0');
}

export const tinyPng = Buffer.from(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==',
    'base64',
);

/** The Inertia page object (component and props) a storefront HTML response embeds. */
export function inertiaPage(html: string): { component?: string; props?: Record<string, any> } {
    return JSON.parse(html.match(/data-page="app" type="application\/json">(.*?)<\/script>/s)?.[1] ?? '{}');
}
