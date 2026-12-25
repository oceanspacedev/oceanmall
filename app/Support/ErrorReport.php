<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Sentry\Breadcrumb;
use Sentry\Event;

/**
 * What leaves the server for Sentry when something fails: where it failed and why, never whose
 * order it was. `config/sentry.php` keeps the SDK from collecting bodies, cookies, query strings and
 * bindings; this is the last gate, and it keeps what is listed here instead of removing what is known
 * to be bad, so a detail a new SDK version adds stays home.
 *
 * A name or an address in a sentence cannot be recognised: never put one in an exception message.
 */
final class ErrorReport
{
    private const string HIDDEN = '[disaring]';

    /** Breadcrumb details that say what ran. Log context, Livewire state and command input can name a buyer. */
    private const array CRUMB_DETAILS = [
        'connectionName', 'executionTimeMs',
        'url', 'http.request.method', 'http.response.status_code',
        'job', 'resolved', 'queue', 'attempts',
        'channel', 'notification', 'exit',
    ];

    public static function clean(Event $event): Event
    {
        foreach ($event->getExceptions() as $exception) {
            $exception->setValue(self::text($exception->getValue()));

            foreach ($exception->getStacktrace()?->getFrames() ?? [] as $frame) {
                $frame->setVars([]);
            }
        }

        if ($event->getMessage() !== null) {
            $event->setMessage(self::text($event->getMessageFormatted() ?? $event->getMessage()));
        }

        if ($event->getTransaction() !== null) {
            $event->setTransaction(self::text($event->getTransaction()));
        }

        foreach (array_keys($event->getContexts()) as $name) {
            if ($name !== 'trace') {
                $event->setContext($name, []);
            }
        }

        return $event
            ->setRequest(self::request($event->getRequest()))
            ->setUser(null)
            ->setExtra([])
            ->setBreadcrumb(array_map(self::breadcrumb(...), $event->getBreadcrumbs()));
    }

    /** Log lines carry whatever their writer put in them: none are sent, whatever LOG_STACK says. */
    public static function drop(): null
    {
        return null;
    }

    public static function text(string $text): string
    {
        // The next line is a provider's answer or PostgreSQL's DETAIL; Laravel appends the SQL with its values.
        $text = Str::before(Str::before(ltrim($text), "\n"), ' (Connection: ');

        if (str_contains($text, 'SQLSTATE[')) {
            $text = self::replace([
                "~(Duplicate entry )'.*'(?= for key )~" => '$1'.self::HIDDEN,
                // Quoted text is a value, unless it names a part of the schema.
                '~(?<!key |column |table |relation |constraint |index |function )([\'"]).*?\1~i' => self::HIDDEN,
            ], $text);
        }

        $text = str_replace(self::secrets(), self::HIDDEN, $text);

        return self::replace([
            '~(://)[^/\s@]+@~' => '$1'.self::HIDDEN.'@',
            '~(\w://[^\s?#"\'`<>]*)[?#][^\s"\'`<>]*~' => '$1',
            '~[\w.+-]+(?:@|%40)[\w-]+(?:\.[\w-]+)+~' => self::HIDDEN,
            '~(?<![\dA-Za-z-])(?:\+?62|0)[\s.-]?8\d(?:[\s.-]?\d){6,11}(?!\d)~' => self::HIDDEN,
            '~\bBearer\s+\S+~i' => self::HIDDEN,
            '~\beyJ[\w-]+\.[\w-]+(?:\.[\w-]+)?~' => self::HIDDEN,
            // Reset tokens, verification hashes, access tokens, signatures.
            '~(?<![A-Za-z0-9])(?=[A-Za-z]*\d)(?=\d*[A-Za-z])[A-Za-z0-9]{32,}(?![A-Za-z0-9])~' => self::HIDDEN,
        ], $text);
    }

    /**
     * The commit this code was deployed from, so Sentry can say which release brought an error.
     */
    public static function release(string $git): ?string
    {
        $head = trim((string) @file_get_contents("{$git}/HEAD"));

        if (str_starts_with($head, 'ref: ')) {
            $ref = substr($head, 5);
            $head = trim((string) @file_get_contents("{$git}/{$ref}"))
                ?: Str::match('~^([0-9a-f]{40}) '.preg_quote($ref, '~').'$~m', (string) @file_get_contents("{$git}/packed-refs"));
        }

        return preg_match('~^[0-9a-f]{40}$~', $head) === 1 ? substr($head, 0, 12) : null;
    }

    /**
     * @param  array<string, mixed>  $request
     * @return array<string, mixed>
     */
    private static function request(array $request): array
    {
        $agent = Arr::first(
            (array) ($request['headers'] ?? []),
            static fn (mixed $value, int|string $name): bool => strtolower((string) $name) === 'user-agent',
        );

        return array_filter([
            'method' => $request['method'] ?? null,
            'url' => isset($request['url']) ? self::text((string) $request['url']) : null,
            'headers' => $agent === null ? null : ['User-Agent' => $agent],
        ]);
    }

    private static function breadcrumb(Breadcrumb $crumb): Breadcrumb
    {
        $details = array_map(
            static fn (mixed $value): mixed => is_string($value) ? self::text($value) : (is_scalar($value) ? $value : null),
            Arr::only($crumb->getMetadata(), self::CRUMB_DETAILS),
        );

        return new Breadcrumb(
            $crumb->getLevel(),
            $crumb->getType(),
            $crumb->getCategory(),
            $crumb->getMessage() === null ? null : self::text($crumb->getMessage()),
            array_filter($details, static fn (mixed $value): bool => $value !== null),
            $crumb->getTimestamp(),
        );
    }

    /**
     * Our own keys, as configured: an address or a message that quotes one is cut whatever it looks like.
     *
     * @return list<string>
     */
    private static function secrets(): array
    {
        $secrets = [];

        foreach (Arr::dot((array) config()->all()) as $name => $value) {
            if (is_string($value) && strlen($value) >= 8 && (
                preg_match('~(?:password|secret)$~i', $name) === 1
                || (preg_match('~(?:key|token)$~i', $name) === 1 && preg_match('~\d~', $value) === 1)
            )) {
                $secrets[] = $value;
                $secrets[] = rawurlencode($value);
            }
        }

        return $secrets;
    }

    /**
     * @param  array<string, string>  $patterns
     */
    private static function replace(array $patterns, string $text): string
    {
        // A pattern that gives up on a text says nothing about it: hide the text.
        return preg_replace(array_keys($patterns), array_values($patterns), $text) ?? self::HIDDEN;
    }
}
