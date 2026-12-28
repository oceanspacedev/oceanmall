<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Client\Response;

/**
 * How the sentences providers wrote in this request or job begin. A courier refusing a parcel quotes its
 * receiver, and our exceptions quote the courier: ErrorReport ends a text where such a sentence begins.
 * Only beginnings are kept, not the answers. Bound as scoped, so they are forgotten with the request or job.
 */
final class ProviderAnswers
{
    private const int KEPT = 5000;

    /** @var array<string, true> */
    private array $sentences = [];

    /** @var array<string, true> what stood alone: a name, or a status */
    private array $words = [];

    public function remember(Response $response): void
    {
        // Reading a stream would take it from whoever asked for it.
        if (! $response->toPsrResponse()->getBody()->isSeekable()) {
            return;
        }

        $said = $response->json();
        $said = is_array($said) ? $said : [$response->body()];

        array_walk_recursive($said, function (mixed $text): void {
            // Codes, references and addresses say what to fix and are no name: INVALID_API_KEY, ORD-20261225-7.
            if (! is_string($text) || preg_match('~^(?:\w+://\S+|(?=\S*[\d_])[\w.:/-]+)$~', $text) === 1) {
                return;
            }

            $line = ErrorReport::line($text);
            $beginning = mb_strtolower(mb_substr($line, 0, 12));

            if (mb_strlen($beginning) >= 4 && preg_match('~[^\pL\pN_.-]~u', $line) === 1) {
                $this->sentences[$beginning] = true;
            } else {
                $this->words += ErrorReport::words($line);
            }
        });

        $this->sentences = array_slice($this->sentences, -self::KEPT, null, true);
        $this->words = array_slice($this->words, -self::KEPT, null, true);
    }

    /** @return array<string, true> */
    public function words(): array
    {
        return $this->words;
    }

    public function cut(string $text, string $by): string
    {
        $lower = mb_strtolower($text);
        $from = strlen($lower);

        foreach ($this->sentences as $beginning => $_) {
            $at = strpos($lower, (string) $beginning);
            $from = $at === false ? $from : min($from, $at);
        }

        return $from === strlen($lower) ? $text : mb_substr($text, 0, mb_strlen(substr($lower, 0, $from))).$by;
    }
}
