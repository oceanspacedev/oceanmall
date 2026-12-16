import { execFileSync } from 'node:child_process';
import { createHmac } from 'node:crypto';
import { appendFileSync, mkdirSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

export const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../..');
export const evidenceDir = path.join(root, 'docs/production-readiness/integration/final');

export function fixture(operation: string, ...args: (string | number)[]) {
    return JSON.parse(execFileSync('php', ['e2e/readiness/integration/fixtures.php', operation, ...args.map(String)], { cwd: root, encoding: 'utf8' }));
}

export function artisan(...args: string[]): string {
    return execFileSync('php', ['artisan', ...args], { cwd: root, encoding: 'utf8', timeout: 120_000 });
}

/** Appends lines to docs/production-readiness/integration/final/<file>. */
export function evidence(file: string, ...lines: string[]): void {
    mkdirSync(evidenceDir, { recursive: true });
    appendFileSync(path.join(evidenceDir, file), `${lines.join('\n')}\n`);
}

const usedSteps = new Set<number>();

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

/**
 * A TOTP code from a 30 s step no earlier call used, with at least 4 s left in it:
 * Shopper accepts each step's code once.
 */
export async function freshTotp(secret: string): Promise<string> {
    let step = Math.floor(Date.now() / 30_000);

    while (usedSteps.has(step) || 30 - Math.floor(Date.now() / 1000) % 30 < 4) {
        await new Promise(resolve => setTimeout(resolve, 1_000));
        step = Math.floor(Date.now() / 30_000);
    }

    usedSteps.add(step);
    const counter = Buffer.alloc(8);
    counter.writeBigUInt64BE(BigInt(step));
    const digest = createHmac('sha1', base32(secret)).update(counter).digest();
    const offset = digest[digest.length - 1] & 0x0f;

    return String((digest.readUInt32BE(offset) & 0x7fffffff) % 1_000_000).padStart(6, '0');
}
