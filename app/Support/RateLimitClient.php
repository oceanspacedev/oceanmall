<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Who a request is counted as by a rate limit. Many visitors can reach the
 * app from one address (a mobile carrier, an office, a proxy), so a guest is
 * counted by its browser session or its phone, and by the address only when
 * it sends neither. Each kind of key has its own prefix: a value a client
 * picks never names another kind's counter.
 *
 * A session or a token costs nothing to replace, so limits() also counts
 * every guest against a ceiling for its address. A visitor who takes a new
 * one for every request gets that ceiling and no more, and uses it up for
 * everybody behind the address: it bounds the damage, it is no defence.
 */
final class RateLimitClient
{
    private const string USER = 'user:';

    /**
     * The signed-in user; else the browser session the store held when the
     * request began (a keyed hash, never the id); else the phone's cart
     * token, which the app sends on every request; else the address.
     */
    public static function key(Request $request): string
    {
        $user = $request->user()?->getAuthIdentifier();

        if ($user !== null) {
            return self::USER.$user;
        }

        $session = CartOwner::loadedSessionKey();

        if ($session !== null) {
            return 'session:'.$session;
        }

        $token = resolve(CustomerCart::class)->tokenFrom($request);

        return $token !== null ? 'device:'.Str::lower($token) : 'ip:'.$request->ip();
    }

    /**
     * $limit per client and, for a guest, $perAddress in the same window for
     * all guests behind the request's address. A key already on $limit
     * prefixes both, so a limiter with two windows keeps them apart.
     *
     * @return list<Limit>
     */
    public static function limits(Request $request, Limit $limit, int $perAddress): array
    {
        $prefix = $limit->key;
        $client = self::key($request);
        $limit->by($prefix.$client);

        if (str_starts_with($client, self::USER)) {
            return [$limit];
        }

        return [new Limit($prefix.'guests:'.$request->ip(), $perAddress, $limit->decaySeconds), $limit];
    }

    /**
     * A signed link opened from a mail, usually without a session: counted
     * per link, else as key(). `signed` reads the signature from the query
     * string, and so does this.
     */
    public static function link(Request $request): string
    {
        $signature = $request->query('signature');

        return is_string($signature) && $signature !== ''
            ? 'link:'.hash('sha256', $signature)
            : self::key($request);
    }

    /**
     * A webhook's counter for the address: calls its check accepts never
     * share one with calls it refuses, so calls nobody can verify never use
     * up the budget of the provider's own.
     */
    public static function webhook(Request $request, bool $genuine): string
    {
        return ($genuine ? 'genuine:' : 'unverified:').$request->ip();
    }

    /**
     * For a webhook without a signature: a call that names $record, a record
     * the store holds, has a counter of its own, so calls for one record
     * never use up another's. Without $record: the counter all of them share.
     */
    public static function webhookRecord(Request $request, string $record = ''): string
    {
        // MySQL finds the record whatever the case of its number.
        return 'record:'.$request->ip().':'.Str::lower($record);
    }

    /**
     * The account an email names, for a budget per account: '' when it names
     * none. MySQL's collation finds "admin@" for countless spellings outside
     * printable ASCII (accents, circled letters, invisible characters), so
     * all of those share one budget, whichever account they are aimed at.
     */
    public static function account(string $email): string
    {
        $email = User::normalizeEmail($email);

        return preg_match('/[^\x21-\x7E]/', $email) === 1 ? 'non-ascii' : $email;
    }
}
