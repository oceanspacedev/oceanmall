<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Client\Response;

/**
 * What providers answered in this request or job. A courier refusing a parcel quotes its receiver, and
 * our exceptions quote the courier: ErrorReport ends a text where an answer begins. Bound as scoped, so
 * the answers are forgotten with the request or job.
 */
final class ProviderAnswers
{
    private const int KEPT = 20;

    /** @var list<Response> */
    private array $answers = [];

    public function remember(Response $answer): void
    {
        $this->answers = [...array_slice($this->answers, 1 - self::KEPT), $answer];
    }

    /** One word alone (PAID, INVALID_API_KEY) is a code and stays; anything longer is the provider talking. */
    public function cut(string $text, string $by): string
    {
        foreach ($this->answers as $answer) {
            $said = $answer->json();
            $said = is_array($said) ? $said : [$answer->body()];

            array_walk_recursive($said, static function (mixed $words) use (&$text, $by): void {
                if (! is_string($words) || preg_match('~[^\w.:/-]~', $words) !== 1) {
                    return;
                }

                $beginning = mb_substr(ErrorReport::line($words), 0, 12);
                $from = mb_strlen($beginning) < 4 ? false : mb_stripos($text, $beginning);

                if ($from !== false) {
                    $text = mb_substr($text, 0, $from).$by;
                }
            });
        }

        return $text;
    }
}
