<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Shopper\Core\Models\Order;
use Symfony\Component\Process\Process;
use Tests\Feature\Orders\SettlementDuringExpiryTest;

/**
 * Opt-in replay. Use one dataset per empty scratch database (commands.md).
 * Don't wrap setup in RefreshDatabase's transaction: the other session must see it.
 */
final class PostgresSettlementDuringExpiryTest extends SettlementDuringExpiryTest
{
    public function refreshDatabase(): void
    {
        $this->assertSame('testing', app()->environment());
        $this->assertSame('pgsql', DB::getDriverName());
        $this->assertSame('127.0.0.1', DB::connection()->getConfig('host'));
        $this->assertMatchesRegularExpression('/^l6_r3_[a-z0-9_]+$/D', DB::getDatabaseName());
        $this->assertSame([], Schema::getTables(schema: 'public'));
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    }

    protected function settle(Order $order, string $driver, string $reference, string $state): void
    {
        // The expiry process is stopped inside its HTTP read. A separate PHP
        // runtime must commit both actions before the stale response is released.
        $worker = new Process([PHP_BINARY, __DIR__.'/settlement-actor.php', (string) $order->id, $driver, $reference, $state], base_path());
        $worker->setTimeout(20)->mustRun();
        $otherPid = (int) trim($worker->getOutput());
        $this->assertGreaterThan(0, $otherPid);
        $this->assertNotSame((int) DB::scalar('select pg_backend_pid()'), $otherPid);
    }
}
