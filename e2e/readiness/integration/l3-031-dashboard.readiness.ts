import { execFileSync } from 'node:child_process';

import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';

import { adminLogin } from '../l3/support';
import { evidence, fixture, root } from './support';

/**
 * L3-031: every /cpanel/dashboard figure against raw SQL on the candidate PostgreSQL database
 * (e2e/readiness/integration/dashboard-sql.php), and the finance gate for a manager without
 * finance.view_dashboard.
 */

const log = 'l3-031-dashboard.txt';
const idr = (value: number) => `Rp ${value.toLocaleString('id-ID')}`;
const digits = (text: string) => Number(text.replace(/[^\d-]/g, ''));

function sql() {
    return JSON.parse(execFileSync('php', ['e2e/readiness/integration/dashboard-sql.php'], { cwd: root, encoding: 'utf8' }));
}

async function figures(page: Page): Promise<string[]> {
    return (await page.locator('main p.font-heading').allInnerTexts()).map(text => text.trim());
}

test('L3-031 dashboard figures match SQL and stay behind the finance gate', async ({ page, browser, baseURL }) => {
    test.setTimeout(240_000);
    evidence(log, `# L3-031 run ${new Date().toISOString()}`);
    await adminLogin(page);
    await page.goto('/cpanel/dashboard');
    await expect(page.getByText('Pendapatan Bersih')).toBeVisible();
    const expected = sql();
    evidence(log, `SQL at ${expected.at}: ${JSON.stringify({ stats: expected.stats, chart_total: expected.chart_total, alerts: expected.alerts })}`);

    const alerts = (await figures(page)).slice(0, 4).map(digits);
    evidence(log, `OperationalAlerts on screen [proofs, disputes, returns, overdue]: ${JSON.stringify(alerts)}`);
    expect(alerts).toEqual([expected.alerts.pending_proofs, expected.alerts.open_disputes, expected.alerts.pending_returns, expected.alerts.overdue_shipments]);

    for (const [key, label] of [['7d', '7 Hari'], ['30d', '30 Hari'], ['mtd', 'Bulan Ini'], ['ytd', 'Tahun Ini']] as const) {
        const update = page.waitForResponse(response => response.request().method() === 'POST' && /\/livewire[^/]*\/update$/.test(new URL(response.url()).pathname));
        await page.getByRole('button', { name: label, exact: true }).click();
        await update;
        const want = expected.stats[key];
        await expect(page.locator('main p.font-heading').nth(4)).toHaveText(idr(want.net_revenue));
        const cards = (await figures(page)).slice(4, 8);
        const margin = (await page.locator('main').getByText(/Margin -?[\d.,]+%/).first().innerText()).replace(/\s+/g, ' ').trim();
        evidence(log, `StatCards ${key}: screen ${JSON.stringify([...cards, margin])} | SQL ${JSON.stringify(want)}`);
        expect(cards).toEqual([idr(want.net_revenue), idr(want.gross_profit), want.orders.toLocaleString('en-US'), idr(want.aov)]);
        expect(margin).toBe(`Margin ${want.margin_pct}%`);
    }

    const chart = (await page.locator('main').getByText(/Total: Rp/).first().innerText()).replace(/\s+/g, ' ').trim();
    evidence(log, `RevenueChart: screen "${chart}" | SQL ${idr(expected.chart_total)}`);
    expect(chart).toBe(`Total: ${idr(expected.chart_total)}`);

    const main = await page.locator('main').innerText();

    for (const row of expected.top as { name: string; total_qty: number; total_sales: number }[]) {
        expect(main).toContain(row.name);
        expect(main).toContain(idr(Number(row.total_sales)));
    }

    evidence(log, `TopSellingProducts: ${expected.top.length} rows, each name and sales figure on screen: ${JSON.stringify(expected.top.map((row: { name: string; total_qty: number; total_sales: number }) => [row.name, Number(row.total_qty), Number(row.total_sales)]))}`);

    for (const row of expected.recent as { number: string; price_amount: number }[]) {
        expect(main).toContain(`#${row.number}`);
    }

    evidence(log, `RecentOrders: the 8 latest numbers are on screen: ${JSON.stringify(expected.recent.map((row: { number: string }) => row.number))}`);

    const manager = fixture('staff', 'manager');
    evidence(log, `throwaway manager ${manager.email}: can finance.view_dashboard=${manager.finance}`);
    expect(manager.finance).toBe(false);
    const context = await browser.newContext({ baseURL });

    try {
        const staff = await context.newPage();
        await staff.goto('/cpanel/login');
        await staff.getByRole('textbox', { name: /email/i }).fill(manager.email);
        await staff.locator('#form\\.password').fill(manager.password);
        await staff.getByRole('button', { name: /masuk|sign in|login/i }).click();
        await staff.waitForLoadState('networkidle');
        const dashboard = await staff.goto('/cpanel/dashboard');
        const body = await staff.locator('body').innerText();
        evidence(log, `manager GET /cpanel/dashboard -> ${dashboard?.status()} at ${new URL(staff.url()).pathname}; finance widgets on screen: ${['Pendapatan Bersih', 'Laba Kotor', 'Laporan Keuangan & PPN', 'Produk Terlaris'].filter(text => body.includes(text))}`);
        expect(body).not.toContain('Pendapatan Bersih');
        expect(body).not.toContain('Laba Kotor');
        expect(body).not.toContain('Laporan Keuangan & PPN');
        const report = await staff.request.get('/cpanel/reports/finance', { maxRedirects: 0 });
        const exported = await staff.request.get('/cpanel/reports/finance/export', { maxRedirects: 0 });
        const landed = await staff.goto('/cpanel/reports/finance');
        const landedBody = await staff.locator('body').innerText();
        evidence(log, `manager GET /cpanel/reports/finance -> ${report.status()} ${report.headers().location ?? ''}; /cpanel/reports/finance/export -> ${exported.status()} ${exported.headers().location ?? ''}; followed in the browser -> ${landed?.status()} at ${new URL(staff.url()).pathname}, finance figures shown: ${/Pendapatan Bersih|Laba Kotor|PPN Keluaran|Net Revenue/.test(landedBody)}`);
        expect([302, 403]).toContain(report.status());
        expect([302, 403]).toContain(exported.status());
        expect(new URL(staff.url()).pathname).not.toBe('/cpanel/reports/finance');
        expect(landedBody).not.toMatch(/Pendapatan Bersih|Laba Kotor|Net Revenue/);
    } finally {
        await context.close();
        evidence(log, `delete manager: ${JSON.stringify(fixture('delete-user', manager.email))}`);
    }
});
