import { expect, test } from '@playwright/test';
import { artisan, loginCpanel, saveEvidence, screenshot } from './helpers';

/**
 * L1-001: the warehouse gets its map pin point in /cpanel (Settings › Locations),
 * which Komerce Delivery quotes and bookings need.
 */
test('L1-001 warehouse pin point is set in cpanel and stored', async ({ page }) => {
    await loginCpanel(page);
    await page.goto('/cpanel/setting/locations/1/edit');

    const latitude = page.getByLabel(/latitude/i);
    const longitude = page.getByLabel(/longitude/i);
    await expect(latitude).toBeVisible();
    await latitude.fill('-6.7222');
    await longitude.fill('108.5508');
    await screenshot(page, 'L1-001-location-form');

    await page.getByRole('button', { name: /simpan|save|update|perbarui/i }).last().click();
    await expect(page.getByText(/berhasil|saved|updated|diperbarui|disimpan/i).first()).toBeVisible({ timeout: 15_000 });

    // The save leaves the form; open it again to read back what was stored.
    await page.goto('/cpanel/setting/locations/1/edit');
    await expect(page.getByLabel(/latitude/i)).toHaveValue(/^-6\.7222/);
    await expect(page.getByLabel(/longitude/i)).toHaveValue(/^108\.5508/);
    await screenshot(page, 'L1-001-location-saved');

    const row = artisan('tinker', '--execute', 'echo json_encode(\\Shopper\\Core\\Models\\Inventory::find(1)->only(["id","name","latitude","longitude","postal_code"]));');
    saveEvidence('L1-001-warehouse.txt', `inventory row after the cpanel save:\n${row}\n`);
    expect(row).toContain('-6.7222');
    expect(row).toContain('108.5508');
});
