<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\StorageDisk;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

final class CheckStorageCommand extends Command
{
    protected $signature = 'storage:check
        {--write : Perform a live write/read/delete round-trip probe on each configured disk}
        {--allow-local : Do not fail when local disks are used in production}';

    protected $description = 'Verify OceanMall storage disks (media, private documents, Livewire temp uploads) for stateless S3/R2/MinIO deployments.';

    public function handle(): int
    {
        $roles = [
            'default' => (string) config('filesystems.default', 'local'),
            'media (cPanel / storefront / Spatie)' => StorageDisk::media(),
            'private (payment proofs / return evidence)' => StorageDisk::private(),
            'livewire_tmp (cPanel temporary uploads)' => StorageDisk::temporaryUpload(),
        ];

        $rows = [];
        $hasLocalWarning = false;

        foreach ($roles as $role => $disk) {
            $cfg = (array) config("filesystems.disks.{$disk}", []);
            $driver = (string) ($cfg['driver'] ?? 'missing');

            if ($driver === 'local') {
                $hasLocalWarning = true;
            }

            $rows[] = [
                $role,
                $disk,
                $driver,
                $driver === 's3' ? (string) ($cfg['bucket'] ?: '(unset)') : (string) ($cfg['root'] ?? '-'),
                $driver === 's3' ? (string) ($cfg['endpoint'] ?: 'aws-default') : '-',
                $driver === 's3' ? (($cfg['disable_acl'] ?? false) ? 'disabled' : (string) ($cfg['visibility'] ?? 'public')) : (string) ($cfg['visibility'] ?? 'private'),
            ];
        }

        $this->table(['Role', 'Disk', 'Driver', 'Bucket / Root', 'Endpoint', 'ACL / Visibility'], $rows);

        if ($hasLocalWarning && app()->isProduction() && ! $this->option('allow-local')) {
            $this->error('Production deployment has local filesystem disk(s). Configure FILESYSTEM_DISK=s3 (and optional AWS_PRIVATE_BUCKET) for stateless horizontal scaling.');

            return self::FAILURE;
        }

        if ($hasLocalWarning) {
            $this->warn('Local disk(s) active. Fine for single-node dev/testing; switch FILESYSTEM_DISK=s3 before multi-node scaling.');
        } else {
            $this->info('All storage roles are routed to non-local cloud object storage (stateless scaling ready).');
        }

        if (! $this->option('write')) {
            return self::SUCCESS;
        }

        $uniqueDisks = array_values(array_unique(array_values($roles)));
        $allPassed = true;

        foreach ($uniqueDisks as $disk) {
            $probePath = '_health/oceanmall-probe-'.Str::uuid().'.txt';
            $payload = 'oceanmall-storage-probe-'.now()->toIso8601String();

            try {
                $storage = Storage::disk($disk);
                $visibility = $disk === StorageDisk::private() || $disk === StorageDisk::temporaryUpload() ? 'private' : 'public';
                $written = $storage->put($probePath, $payload, ['visibility' => $visibility]);

                if (! $written || ! $storage->exists($probePath) || $storage->get($probePath) !== $payload) {
                    throw new \RuntimeException('Probe read-back mismatch.');
                }

                $storage->delete($probePath);
                $this->info("[OK] Disk [{$disk}] passed write/exists/read/delete probe.");
            } catch (Throwable $e) {
                $allPassed = false;
                $this->error("[FAIL] Disk [{$disk}] probe failed: {$e->getMessage()}");
            }
        }

        return $allPassed ? self::SUCCESS : self::FAILURE;
    }
}
