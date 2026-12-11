<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\User;

/**
 * Fired after the staff user's row is locked and before that row is trusted.
 * Production has no listener. Tests apply a competing write here, then the
 * mutation re-reads. SQLite drops FOR UPDATE, so this is not a second
 * PostgreSQL transaction waiting on the lock.
 */
final class StaffTwoFactorRowLocked
{
    public function __construct(public User $user) {}
}
