<?php

declare(strict_types=1);

namespace App\Models;

use App\Payment\ConfirmFirstAttempt;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * What a card payment confirmed before its order existed became, once a
 * return decided it: its order (order_id), or a reversal the store claimed
 * (reversed_at once the provider confirmed it; a row with neither is a
 * payment staff check by hand). One row per driver and reference: two
 * returns that loaded the same open payment from the session settle it once.
 *
 * @property int|null $order_id
 * @property Carbon|null $reversed_at
 */
#[Unguarded]
final class ConfirmFirstOutcome extends Model
{
    protected $table = 'confirm_first_outcomes';

    public static function of(ConfirmFirstAttempt $attempt): ?self
    {
        return self::query()
            ->where('driver', $attempt->driver)
            ->where('reference', $attempt->reference)
            ->first();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['order_id' => 'integer', 'reversed_at' => 'datetime'];
    }
}
