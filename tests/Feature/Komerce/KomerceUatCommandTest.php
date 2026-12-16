<?php

declare(strict_types=1);

namespace Tests\Feature\Komerce;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Shopper\Core\Models\Inventory;
use Tests\TestCase;

final class KomerceUatCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMockingConsoleOutput();
    }

    public function test_uat_command_fails_closed_when_production_gates_are_missing(): void
    {
        // The machine running the suite must not supply a backup: no backup env
        // (BACKUP_DISK, DB_BACKUP_PATH) and no files under storage/app/backups.
        config()->set('komerce.uat.backup_disk', null);
        config()->set('komerce.uat.db_backup_path', null);
        $this->app->useStoragePath(sys_get_temp_dir().'/oceanmall-uat-no-backups-'.bin2hex(random_bytes(4)));

        Http::fake([
            '*' => Http::response(['meta' => ['code' => 401]], 401),
        ]);

        $payload = $this->runUat();

        $this->assertSame(1, $payload['exit']);
        $this->assertFalse($payload['json']['production_ready']);
        $this->assertSame([
            'live_sandbox_pay_to_awb',
            'production_keys_and_webhook',
            'production_database_and_backup',
            'queue_worker_and_scheduler',
            'inventory_rajaongkir_origins',
            'volume_monitoring_oncall',
        ], array_column($payload['json']['gates'], 'id'));
        $connection = (string) config('database.default');
        $driver = (string) config('database.connections.'.$connection.'.driver', $connection);
        $expectedDbGateStatus = in_array($driver, ['sqlite', ''], true) ? 'FAIL' : 'PARTIAL';

        $this->assertContains($this->gate($payload, 'live_sandbox_pay_to_awb')['status'], ['FAIL', 'BLOCKED']);
        $this->assertSame('FAIL', $this->gate($payload, 'production_keys_and_webhook')['status']);
        $dbGate = $this->gate($payload, 'production_database_and_backup');
        $this->assertSame($expectedDbGateStatus, $dbGate['status']);
        if ($expectedDbGateStatus === 'PARTIAL') {
            $this->assertStringContainsString('backup', $dbGate['detail']);
        }
        $this->assertSame('FAIL', $this->gate($payload, 'queue_worker_and_scheduler')['status']);
        $this->assertSame('FAIL', $this->gate($payload, 'volume_monitoring_oncall')['status']);
    }

    public function test_uat_command_does_not_print_secrets(): void
    {
        config()->set('komerce.payment_api_key', 'super-secret-uat-key-xyz');
        config()->set('komerce.shipping_cost_api_key', 'super-secret-cost-key-xyz');
        config()->set('komerce.shipping_delivery_api_key', 'super-secret-delivery-key-xyz');
        config()->set('komerce.webhook_secret', 'super-secret-webhook-xyz');

        Http::fake([
            '*' => Http::response(['meta' => ['code' => 401]], 401),
        ]);

        $payload = $this->runUat();

        $this->assertSame(1, $payload['exit']);
        $this->assertStringNotContainsString('super-secret-uat-key-xyz', $payload['raw']);
        $this->assertStringNotContainsString('super-secret-cost-key-xyz', $payload['raw']);
        $this->assertStringNotContainsString('super-secret-delivery-key-xyz', $payload['raw']);
        $this->assertStringNotContainsString('super-secret-webhook-xyz', $payload['raw']);
    }

    public function test_origins_are_partial_when_every_location_has_an_id_but_cost_is_offline(): void
    {
        $inventory = Inventory::factory()->create([
            'name' => 'OceanMall Cirebon',
            'city' => 'Cirebon',
        ]);
        $inventory->setAttribute('rajaongkir_origin_id', '17248');
        $inventory->setAttribute('latitude', -6.732);
        $inventory->setAttribute('longitude', 108.5523);
        $inventory->save();

        Http::fake([
            '*' => Http::response(['meta' => ['code' => 401]], 401),
        ]);

        $payload = $this->runUat();
        $origins = $this->gate($payload, 'inventory_rajaongkir_origins');

        $this->assertSame(1, $payload['exit']);
        $this->assertSame('PARTIAL', $origins['status']);
        $this->assertStringContainsString('17248', $origins['detail']);
    }

    public function test_origins_fail_when_a_location_has_no_pin_point(): void
    {
        $inventory = Inventory::factory()->create([
            'name' => 'OceanMall Cirebon',
            'city' => 'Cirebon',
            'latitude' => null,
            'longitude' => null,
        ]);
        $inventory->setAttribute('rajaongkir_origin_id', '17248');
        $inventory->save();

        Http::fake([
            '*' => Http::response(['meta' => ['code' => 200, 'status' => 'success'], 'data' => []]),
        ]);

        $payload = $this->runUat();
        $origins = $this->gate($payload, 'inventory_rajaongkir_origins');

        $this->assertSame('FAIL', $origins['status']);
        $this->assertStringContainsString('Pinpoint', $origins['detail']);
        $this->assertStringContainsString('OceanMall Cirebon', $origins['detail']);
    }

    public function test_skip_live_probe_does_not_call_http(): void
    {
        Http::fake();

        $exit = Artisan::call('komerce:uat', [
            '--json' => true,
            '--skip-live-probe' => true,
        ]);

        $this->assertSame(1, $exit);
        Http::assertNothingSent();
    }

    public function test_uat_command_reads_backup_and_monitoring_flags_from_config_for_config_cache_parity(): void
    {
        config()->set('komerce.uat.backup_disk', 's3');
        config()->set('komerce.uat.sentry_dsn', 'https://example@sentry.invalid/1');
        config()->set('komerce.uat.nightwatch_enabled', true);

        Http::fake();

        $exit = Artisan::call('komerce:uat', [
            '--json' => true,
            '--skip-live-probe' => true,
        ]);
        $json = json_decode(Artisan::output(), true);
        $this->assertIsArray($json);
        $this->assertSame(1, $exit);

        $payload = ['json' => $json];
        $monitoring = $this->gate($payload, 'volume_monitoring_oncall');
        $this->assertSame('PARTIAL', $monitoring['status']);
        $this->assertStringContainsString('Ada alat observability', $monitoring['detail']);

        $dbGate = $this->gate($payload, 'production_database_and_backup');
        $connection = (string) config('database.default');
        $driver = (string) config('database.connections.'.$connection.'.driver', $connection);

        if (in_array($driver, ['sqlite', ''], true)) {
            $this->assertSame('FAIL', $dbGate['status']);
            $this->assertStringContainsString('env backup=yes', $dbGate['detail']);
        } else {
            $this->assertSame('PASS', $dbGate['status']);
            $this->assertStringContainsString('backup terdeteksi', $dbGate['detail']);
        }
    }

    /**
     * @return array{exit: int, raw: string, json: array<string, mixed>}
     */
    private function runUat(): array
    {
        $exit = Artisan::call('komerce:uat', ['--json' => true]);
        $raw = Artisan::output();
        $json = json_decode($raw, true);

        $this->assertIsArray($json, $raw);

        return [
            'exit' => $exit,
            'raw' => $raw,
            'json' => $json,
        ];
    }

    /**
     * @param  array{json: array<string, mixed>}  $payload
     * @return array{id: string, syarat: string, status: string, detail: string}
     */
    private function gate(array $payload, string $id): array
    {
        foreach ($payload['json']['gates'] as $gate) {
            if (($gate['id'] ?? null) === $id) {
                return $gate;
            }
        }

        $this->fail('Missing UAT gate '.$id);
    }
}
