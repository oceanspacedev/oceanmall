<?php

declare(strict_types=1);

namespace App\Auth;

use App\Models\User;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use SensitiveParameter;

/**
 * The web guard resolves its signed-in user from the session id or the
 * remember-me cookie through these two lookups, whatever stores the session.
 * A suspended or anonymized account resolves to nobody, so every session and
 * remember-me cookie it already holds is a guest on its next request, and
 * EndRevokedSession ends that session. Credential lookups (login, password
 * reset) still find it, so login can say why it is refused.
 */
final class ActiveAccountUserProvider extends EloquentUserProvider
{
    public function retrieveById($identifier): ?Authenticatable
    {
        return $this->unlessRevoked(parent::retrieveById($identifier));
    }

    public function retrieveByToken($identifier, #[SensitiveParameter] $token): ?Authenticatable
    {
        return $this->unlessRevoked(parent::retrieveByToken($identifier, $token));
    }

    private function unlessRevoked(?Authenticatable $user): ?Authenticatable
    {
        return $user instanceof User && $user->accessRevoked() ? null : $user;
    }
}
