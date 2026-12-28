<?php

declare(strict_types=1);

namespace Tests\Unit\Config;

use Tests\TestCase;

/**
 * Staging, 2026-12-26: a job was taken up by a second worker while the first
 * still held it, and both wrote it to failed_jobs.
 */
final class QueueRetryAfterTest extends TestCase
{
    public function test_a_job_is_offered_again_only_after_its_worker_gave_up(): void
    {
        preg_match('/queue:work --tries=\d+ --timeout=(\d+)/', (string) file_get_contents(base_path('docs/deployment.md')), $worker);

        foreach (['database', 'redis'] as $connection) {
            $this->assertGreaterThan((int) $worker[1], config("queue.connections.{$connection}.retry_after"), $connection);
        }
    }
}
