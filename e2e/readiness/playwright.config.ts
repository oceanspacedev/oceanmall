import { defineConfig, devices } from '@playwright/test';

/**
 * Business-scenario specs of the production readiness run.
 * Each lane keeps its specs in e2e/readiness/<lane>/ as `*.readiness.ts` and runs them
 * against its own environment:
 *
 *   QA_BASE_URL=http://127.0.0.1:8110 npx playwright test -c e2e/readiness/playwright.config.ts l1
 *
 * The storefront suite keeps its own config: it matches `*.spec.ts`, so it never runs these.
 */
export default defineConfig({
    testDir: '.',
    testMatch: '**/*.readiness.ts',
    fullyParallel: false,
    workers: 1,
    timeout: 120_000,
    expect: { timeout: 15_000 },
    reporter: [['list']],
    outputDir: '../../test-results/readiness',
    use: {
        baseURL: process.env.QA_BASE_URL || 'http://127.0.0.1:8100',
        trace: 'retain-on-failure',
        screenshot: 'only-on-failure',
        locale: 'id-ID',
        timezoneId: 'Asia/Jakarta',
    },
    projects: [
        {
            name: 'chromium',
            use: { ...devices['Desktop Chrome'] },
        },
    ],
});
