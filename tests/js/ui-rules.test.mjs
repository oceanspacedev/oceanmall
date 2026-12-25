// The storefront and the app share one type scale and one palette
// (resources/css/app.css, mobile/tailwind.config.js, mobile/global.css).
// This reads every screen and component and refuses what steps outside them.
import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import path from 'node:path';
import { it } from 'node:test';
import { fileURLToPath } from 'node:url';

const ROOT = fileURLToPath(new URL('../..', import.meta.url));

const PALETTE =
    'slate|gray|zinc|neutral|stone|red|orange|amber|yellow|lime|green|emerald|teal|cyan|sky|blue|indigo|violet|purple|fuchsia|pink|rose';

// Third-party marks keep their own colours.
const LOGOS = [
    'resources/js/components/app-logo.vue',
    'resources/js/components/shop/brand-shopper.vue',
    'resources/js/components/shop/brand-vue.vue',
];

// The wordmark, and numbers a shopper copies digit by digit.
const SPACED_LETTERS = [
    'mobile/app/two-factor.tsx',
    'mobile/components/payment-panel.tsx',
    'resources/js/components/shop/payment-instructions-panel.vue',
    'resources/js/layouts/auth/auth-simple-layout.vue',
    'resources/js/layouts/storefront/store-footer.vue',
    'resources/js/layouts/storefront/store-header.vue',
];

const RULES = [
    {
        rule: 'text sizes come from the scale: text-2xs, xs, sm, base, xl, 2xl',
        pattern: /(?<![\w-])(?:text-\[[\d.]+(?:px|rem)\]|text-(?:lg|[3-9]xl)|leading-\[)/g,
    },
    {
        rule: 'weights are font-normal, font-medium and font-semibold',
        pattern: /(?<![\w-])font-(?:bold|extrabold|black)\b/g,
    },
    {
        rule: 'sentence case, upright, normal letter spacing',
        pattern: /(?<![\w-])(?:uppercase|italic|tracking-[\w[])/g,
        except: SPACED_LETTERS,
    },
    {
        rule: 'colours come from the tokens',
        pattern: new RegExp(
            `(?<![\\w-])(?:bg|text|border|ring|from|via|to|fill|stroke|divide)-(?:(?:${PALETTE})-\\d|\\[#)|(?<=["'])#[0-9a-fA-F]{6}(?=["'])`,
            'g',
        ),
        except: [...LOGOS, 'mobile/lib/theme.ts'],
    },
    {
        rule: 'name what a transition changes, and keep things in place on hover',
        pattern: /(?<![\w-])(?:transition-all|(?:group-)?hover:-?(?:scale|translate)-|animate-(?:ping|bounce))/g,
    },
];

function* sources(dir, extension) {
    for (const entry of readdirSync(path.join(ROOT, dir), {
        withFileTypes: true,
    })) {
        const file = `${dir}/${entry.name}`;

        if (entry.isDirectory()) {
            yield* sources(file, extension);
        } else if (entry.name.endsWith(extension)) {
            yield file;
        }
    }
}

const files = [
    ...sources('resources/js', '.vue'),
    ...sources('mobile/app', '.tsx'),
    ...sources('mobile/components', '.tsx'),
];

for (const { rule, pattern, except = [] } of RULES) {
    it(rule, () => {
        const found = files
            .filter((file) => !except.includes(file))
            .flatMap((file) =>
                readFileSync(path.join(ROOT, file), 'utf8')
                    .split('\n')
                    .flatMap((line, index) =>
                        [...line.matchAll(pattern)].map(
                            ([match]) => `${file}:${index + 1} ${match}`,
                        ),
                    ),
            );

        assert.deepEqual(found, []);
    });
}
