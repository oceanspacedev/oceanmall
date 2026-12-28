<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\StorageDisk;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class CheckStorageCommand extends Command
{
    protected $signature = 'storage:check
        {--write : Write, read and delete a probe on each disk, and open it as a visitor would}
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

        $media = StorageDisk::media();
        $exposed = array_keys(array_filter([
            'transfer proofs and return photos' => $this->sharesBucket(StorageDisk::private(), $media),
            'temporary uploads' => $this->sharesBucket(StorageDisk::temporaryUpload(), $media),
        ]));

        if ($exposed !== []) {
            $this->error('Private files ('.implode(', ', $exposed).') go to the bucket of the product images, which anyone may read. Set AWS_PRIVATE_BUCKET to a second bucket without public access, then run php artisan config:clear.');

            return self::FAILURE;
        }

        if ($hasLocalWarning && app()->isProduction() && ! $this->option('allow-local')) {
            $this->error('Production deployment has local filesystem disk(s). Configure FILESYSTEM_DISK=s3 and AWS_PRIVATE_BUCKET for stateless horizontal scaling.');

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
            try {
                $this->info("[OK] Disk [{$disk}] ".$this->probe($disk));
            } catch (Throwable $e) {
                $allPassed = false;
                $this->error("[FAIL] Disk [{$disk}] probe failed: {$e->getMessage()}");
            }
        }

        return $allPassed ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Writes, reads and deletes one object. On S3 it is also opened by its plain URL, as a visitor
     * would: an accepted write does not say who may read it (SeaweedFS 4.40 stores a "public-read"
     * object as private, and a public bucket policy opens an object stored as private).
     */
    private function probe(string $disk): string
    {
        $storage = Storage::disk($disk);
        $path = '_health/oceanmall-probe-'.Str::uuid().'.txt';
        $payload = 'oceanmall-storage-probe-'.now()->toIso8601String();
        $private = in_array($disk, [StorageDisk::private(), StorageDisk::temporaryUpload()], true);

        if (! $storage->put($path, $payload, ['visibility' => $private ? 'private' : 'public'])) {
            throw new RuntimeException('Probe could not be written.');
        }

        try {
            if (! $storage->exists($path) || $storage->get($path) !== $payload) {
                throw new RuntimeException('Probe read-back mismatch.');
            }

            $url = StorageDisk::isS3($disk) ? $storage->url($path) : null;
            $answer = $url === null ? null : Http::timeout(10)->get($url);
        } finally {
            $storage->delete($path);
        }

        if ($answer === null) {
            return 'passed write/exists/read/delete probe.';
        }

        $opened = $answer->successful() && $answer->body() === $payload;

        if ($private && $opened) {
            throw new RuntimeException("Anyone can open its files without login ({$url}). Remove public access from this bucket: it holds transfer proofs and return photos.");
        }

        if (! $private && ! $opened) {
            throw new RuntimeException("Visitors cannot open its images (HTTP {$answer->status()} for {$url}). Allow anonymous read (not list) on this bucket and check AWS_URL.");
        }

        return 'passed write/exists/read/delete probe, and '.($private ? 'refuses visitors.' : 'visitors can open its images.');
    }

    private function sharesBucket(string $disk, string $media): bool
    {
        if (! StorageDisk::isS3($disk) || ! StorageDisk::isS3($media)) {
            return false;
        }

        $bucket = static fn (string $name): array => [
            (string) config("filesystems.disks.{$name}.endpoint"),
            (string) config("filesystems.disks.{$name}.bucket"),
        ];

        return $bucket($disk) === $bucket($media);
    }
}
