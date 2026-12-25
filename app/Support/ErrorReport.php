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
 * A text ends where a provider's answer begins (ProviderAnswers), and loses every word the visitor typed
 * in this request, whatever the field. The whole text stays in the server's own log. A name read from
 * the database cannot be recognised: never put it in an exception message.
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
        '~\?[\w.\[\]%-]+[=&][^\s"\'`<>]*~' => '',
        '~[\w.+%-]+(?:@|%40)[\w-]+(?:\.[\w-]+)+~' => self::HIDDEN,
        '~(^|[^\dA-Za-z-])\(?(?:\+?62|0)\)?(?:[ ().-]{0,3}\d){7,}~' => '$1'.self::HIDDEN,
        '~\bBearer \S+~i' => self::HIDDEN,
        '~\beyJ[\w-]+\.[\w-]+(?:\.[\w-]+)?~' => self::HIDDEN,
        // Reset tokens, verification hashes, access tokens, signatures.
        '~\b(?=[A-Za-z]*\d)(?=\d*[A-Za-z])[A-Za-z0-9]{32,}~' => self::HIDDEN,
    ];

    /**
     * @param  list<string>  $secrets
     * @param  array<string, true>  $typed
     */
    private function __construct(private array $secrets, private array $typed, private ProviderAnswers $answers) {}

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

    /** The first line, without the spaces a phone number could hide in. */
    public static function line(string $text): string
    {
        $line = mb_strcut(Str::before(ltrim($text), "\n"), 0, 4 * self::LONGEST);

        return trim(preg_replace('~\s+~u', ' ', $line) ?? $line);
    }

    private static function here(): self
    {
        return new self(self::secrets(), self::typed(), app(ProviderAnswers::class));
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
        $agent = (array) Arr::first(
            (array) ($request['headers'] ?? []),
            static fn (mixed $value, int|string $name): bool => strtolower((string) $name) === 'user-agent',
        );

        return array_filter([
            'method' => $request['method'] ?? null,
            'url' => isset($request['url']) ? $this->say((string) $request['url']) : null,
            'headers' => $agent === [] ? null : ['User-Agent' => $this->say((string) reset($agent))],
        ]);
    }

    private function breadcrumb(Breadcrumb $crumb): ?Breadcrumb
    {
        $details = self::CRUMBS[$crumb->getCategory()] ?? null;

        if ($details === null) {
            return null;
        }

        // Eloquent writes the ids of an eager load into the statement.
        $message = $crumb->getMessage() === null ? null : $this->say($this->replace(['~\bin \([\d, ]+\)~i' => 'in (...)'], $crumb->getMessage()));

        return new Breadcrumb(
            $crumb->getLevel(),
            $crumb->getType(),
            $crumb->getCategory(),
            $message,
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
        $text = Str::before(self::line($text), ' (Connection: ');

        if (str_contains($text, 'SQLSTATE[')) {
            $text = $this->database($text);
        }

        $text = $this->answers->cut(str_replace($this->secrets, self::HIDDEN, $text), self::HIDDEN);

        // Not half an address: the word that is cut goes as a whole.
        if (strlen($text) > self::LONGEST) {
            $text = $this->replace(['~(?<![^ ])[^ ]*$~' => '...'], substr($text, 0, self::LONGEST));
        }

        return preg_replace_callback(
            '~%[0-9a-f]{2}|[\pL\pN_]+~iu',
            fn (array $word): string => isset($this->typed[mb_strtolower($word[0])]) ? self::HIDDEN : $word[0],
            $this->replace(self::PATTERNS, $text),
        ) ?? self::HIDDEN;
    }

    /** A driver quotes the value it refused, quotes in it and all; the parts of the schema it names may stay. */
    private function database(string $text): string
    {
        // PostgreSQL: nothing but the schema is quoted.
        if (preg_match('~[\'"]~', $this->replace(['~\b(?:column|constraint|relation|table|index) "[\w.$]+"~' => ''], $text)) !== 1) {
            return $text;
        }

        // MySQL names the key or column last.
        return rtrim((string) strtok($text, '\'"')).Str::match('~( for (?:key|column) \'[\w.$]+\'(?: at row \d+)?)$~', $text);
    }

    /**
     * The words of what the visitor sent and of the account they use. A Livewire snapshot (JSON) is ours.
     *
     * @return array<string, true>
     */
    private static function typed(): array
    {
        $said = [request()->all(), Auth::hasUser() ? Arr::only(Auth::user()->getAttributes(), ['first_name', 'last_name', 'email', 'phone_number']) : []];
        $typed = [];

        array_walk_recursive($said, static function (mixed $value) use (&$typed): void {
            if (! is_string($value) || str_starts_with($value, '{')) {
                return;
            }

            // A mail provider is no person: "gmail.com" stays.
            preg_match_all('~[\pL\pN_]+~u', (string) preg_replace('~@[\w.-]+~', ' ', $value), $words);

            foreach ($words[0] as $word) {
                // Two letters are a name (Li) or a preposition (di).
                if (preg_match('~\pL~u', $word) === 1 && (mb_strlen($word) > 2 || preg_match('~^\P{Ll}\pL$~u', $word) === 1)) {
                    $typed[mb_strtolower($word)] = true;
                }
            }
        });

        return $typed;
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
            // The names of a session, cache or database key are no secrets.
            if (is_string($value) && strlen($value) >= 4 && ! str_contains($value, '\\')
                && preg_match('~(?:password|secret|token|(?<!session\.|cache\.|pivot_|morph_|foreign_)key)$~i', $name) === 1) {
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
