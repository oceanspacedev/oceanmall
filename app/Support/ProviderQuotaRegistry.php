<?php

declare(strict_types=1);

namespace App\Support;

use Closure;
use Throwable;

/**
 * Neutral registry for shipping / payment provider quota meters displayed on
 * the /cpanel operational dashboard without coupling core UI to integration classes.
 */
final class ProviderQuotaRegistry
{
    /** @var array<string, Closure(): ?array<string, mixed>> */
    private array $resolvers = [];

    /**
     * Does a provider error say that a quota is used up? The address it names
     * does not count: a search that timed out carries "limit=10" in it.
     */
    public static function blamedBy(Throwable $error): bool
    {
        $text = (string) preg_replace('#https?://\S+#i', '', $error->getMessage());

        return preg_match('/(\b429\b|quota|kuota|limit|too many|exhausted)/i', $text) === 1;
    }

    /**
     * @param  Closure(): ?array<string, mixed>  $resolver
     */
    public function extend(string $key, Closure $resolver): void
    {
        $this->resolvers[$key] = $resolver;
    }

    /**
     * @return list<array{
     *   provider: string,
     *   label: string,
     *   used: int,
     *   limit: int|null,
     *   exhausted: bool,
     *   exhausted_until: string|null,
     *   plan: string|null
     * }>
     */
    public function all(): array
    {
        $items = [];

        foreach ($this->resolvers as $key => $resolver) {
            try {
                $entry = $resolver();
            } catch (Throwable) {
                continue;
            }

            if (! is_array($entry)) {
                continue;
            }

            $items[] = [
                'provider' => (string) ($entry['provider'] ?? $key),
                'label' => (string) ($entry['label'] ?? $key),
                'used' => (int) ($entry['used'] ?? 0),
                'limit' => isset($entry['limit']) ? (int) $entry['limit'] : null,
                'exhausted' => (bool) ($entry['exhausted'] ?? false),
                'exhausted_until' => isset($entry['exhausted_until']) ? (string) $entry['exhausted_until'] : null,
                'plan' => isset($entry['plan']) ? (string) $entry['plan'] : null,
            ];
        }

        return $items;
    }
}
