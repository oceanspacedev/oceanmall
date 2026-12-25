<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\ExceptionDataBag;
use Sentry\ExceptionMechanism;
use Sentry\Stacktrace;

/**
 * What leaves the server for Sentry when something fails: where it failed and why, never whose
 * order it was. `config/sentry.php` keeps the SDK from collecting bodies, cookies, query strings and
 * bindings; this is the last gate. It writes a new report from the details listed here instead of
 * removing what is known to be bad, so a detail a new SDK version adds stays home.
 *
 * A name in a message is cut when this request or job handled it (PersonalWords). One read from the
 * database cannot be recognised: never put it in an exception message.
 */
final readonly class ErrorReport
{
    private const string HIDDEN = '[disaring]';

    private const int LONGEST = 500;

    /** The steps that led to an error, and the details that say what ran. Log lines are not among them. */
    private const array CRUMBS = [
        'route' => [],
        'livewire' => [],
        'db.sql.query' => ['connectionName', 'executionTimeMs'],
        'http' => ['url', 'http.request.method', 'http.response.status_code'],
        'queue.job' => ['resolved', 'queue', 'attempts'],
        'artisan.command' => ['exit'],
        'notification.sent' => ['channel', 'notification'],
    ];

    /** Resource-like tokens and contacts, wherever they stand. The browser's list is resources/js/lib/error-privacy.ts. */
    private const array PATTERNS = [
        '~(://)[^/\s@]+@~' => '$1'.self::HIDDEN.'@',
        '~(\w://[^\s?#"\'`<>]*)[?#][^\s"\'`<>]*~' => '$1',
        '~([\w/])\?[\w.\[\]%-]+=[^\s"\'`<>]*~' => '$1',
        '~[\w.+%-]+(?:@|%40)[\w-]+(?:\.[\w-]+)+~' => self::HIDDEN,
        '~(^|[^\dA-Za-z-])\(?(?:\+?62|0)\)?[\s().-]{0,3}8\d(?:[\s().-]{0,2}\d){6,11}(?!\d)~' => '$1'.self::HIDDEN,
        '~\bBearer\s+\S+~i' => self::HIDDEN,
        '~\beyJ[\w-]+\.[\w-]+(?:\.[\w-]+)?~' => self::HIDDEN,
        // Reset tokens, verification hashes, access tokens, signatures.
        '~\b(?=[A-Za-z]*\d)(?=\d*[A-Za-z])[A-Za-z0-9]{32,}~' => self::HIDDEN,
    ];

    /** @param list<string> $secrets */
    private function __construct(private array $secrets, private ?string $people) {}

    public static function clean(Event $event): Event
    {
        return self::here()->rewrite($event);
    }

    public static function text(string $text): string
    {
        return self::here()->say($text);
    }

    /** Traces, log lines, metrics: not cleaned, so not sent, whatever LOG_STACK says. */
    public static function drop(): null
    {
        return null;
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

    private static function here(): self
    {
        $people = app(PersonalWords::class);
        $people->hear(request()->all());

        if (Auth::hasUser()) {
            $people->hear(Arr::only(Auth::user()->getAttributes(), ['first_name', 'last_name', 'email', 'phone_number']));
        }

        return new self(self::secrets(), $people->pattern());
    }

    private function rewrite(Event $event): Event
    {
        $report = Event::createEvent($event->getId())
            ->setTimestamp($event->getTimestamp())
            ->setLevel($event->getLevel())
            ->setLogger($event->getLogger())
            ->setEnvironment($event->getEnvironment())
            ->setRelease($event->getRelease())
            ->setServerName($event->getServerName())
            ->setSdkIdentifier($event->getSdkIdentifier())
            ->setSdkVersion($event->getSdkVersion())
            ->setOsContext($event->getOsContext())
            ->setRuntimeContext($event->getRuntimeContext())
            ->setTransaction($event->getTransaction() === null ? null : $this->say($event->getTransaction()))
            ->setTags(Arr::only($event->getTags(), ['command']))
            ->setRequest($this->request($event->getRequest()))
            ->setExceptions(array_map($this->exception(...), $event->getExceptions()))
            ->setStacktrace($this->withoutArguments($event->getStacktrace()))
            ->setBreadcrumb(array_values(array_filter(array_map($this->breadcrumb(...), $event->getBreadcrumbs()))));

        if ($event->getMessage() !== null) {
            $report->setMessage($this->say($event->getMessageFormatted() ?? $event->getMessage()));
        }

        return $report->setContext('trace', Arr::only($event->getContexts()['trace'] ?? [], ['trace_id', 'span_id']));
    }

    private function exception(ExceptionDataBag $exception): ExceptionDataBag
    {
        $this->withoutArguments($exception->getStacktrace());

        if ($exception->getMechanism() !== null) {
            $exception->setMechanism(new ExceptionMechanism($exception->getMechanism()->getType(), $exception->getMechanism()->isHandled()));
        }

        return $exception->setValue($this->say($exception->getValue()));
    }

    private function withoutArguments(?Stacktrace $stacktrace): ?Stacktrace
    {
        foreach ($stacktrace?->getFrames() ?? [] as $frame) {
            $frame->setVars([]);
        }

        return $stacktrace;
    }

    /**
     * @param  array<string, mixed>  $request
     * @return array<string, mixed>
     */
    private function request(array $request): array
    {
        $agent = Arr::first(
            (array) ($request['headers'] ?? []),
            static fn (mixed $value, int|string $name): bool => strtolower((string) $name) === 'user-agent',
        );

        return array_filter([
            'method' => $request['method'] ?? null,
            'url' => isset($request['url']) ? $this->say((string) $request['url']) : null,
            'headers' => $agent === null ? null : ['User-Agent' => $agent],
        ]);
    }

    private function breadcrumb(Breadcrumb $crumb): ?Breadcrumb
    {
        $details = self::CRUMBS[$crumb->getCategory()] ?? null;

        if ($details === null) {
            return null;
        }

        $message = $crumb->getMessage() === null ? null : $this->say($crumb->getMessage());

        return new Breadcrumb(
            $crumb->getLevel(),
            $crumb->getType(),
            $crumb->getCategory(),
            // Eloquent writes the ids of an eager load into the statement.
            $message === null ? null : $this->replace(['~\bin \([\d, ]+\)~i' => 'in (...)'], $message),
            array_map(
                fn (mixed $value): mixed => is_string($value) ? $this->say($value) : $value,
                array_filter(Arr::only($crumb->getMetadata(), $details), is_scalar(...)),
            ),
            $crumb->getTimestamp(),
        );
    }

    private function say(string $text): string
    {
        // The next line is a provider's answer or PostgreSQL's DETAIL; Laravel appends the SQL with its values.
        $text = Str::before(Str::before(ltrim($text), "\n"), ' (Connection: ');

        if (str_contains($text, 'SQLSTATE[')) {
            $text = $this->database($text);
        }

        $text = str_replace($this->secrets, self::HIDDEN, $text);

        // Not half an address: the word that is cut goes as a whole.
        if (strlen($text) > self::LONGEST) {
            $text = $this->replace(['~(?<!\S)\S*$~' => '...'], substr($text, 0, self::LONGEST));
        }

        $text = $this->replace(self::PATTERNS, $text);

        return $this->people === null ? $text : $this->replace([$this->people => self::HIDDEN], $text);
    }

    /**
     * A driver quotes the value it refused, quotes in it and all: kept are what stands before the first
     * quote and the parts of the schema it names.
     */
    private function database(string $text): string
    {
        preg_match_all('~\b(?:key|column|constraint|relation|table|index) ([\'"])[\w.$]+\1~i', $text, $schema);

        return implode(' ', [rtrim((string) strtok($text, '\'"')), ...$schema[0]]);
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
            if (is_string($value) && strlen($value) >= 8 && ! str_contains($value, '\\') && (
                preg_match('~(?:password|secret|(?:secret|api|server|client|access|private)_key|callback_token)$~i', $name) === 1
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
    private function replace(array $patterns, string $text): string
    {
        // A pattern that gives up on a text says nothing about it: hide the text.
        return preg_replace(array_keys($patterns), array_values($patterns), $text) ?? self::HIDDEN;
    }
}
