<?php

declare(strict_types=1);

namespace App\Concerns;

use App\Models\User;
use Illuminate\Contracts\Validation\Rule;
use Illuminate\Validation\Rules\Password;

trait PasswordValidationRules
{
    /** @return array<int, Rule|string> */
    protected function passwordRules(?User $user = null): array
    {
        return ['required', 'string', $this->newPasswordRule($user), 'confirmed'];
    }

    /** @return array<int, string> */
    protected function currentPasswordRules(): array
    {
        return ['bail', 'required', 'string', 'current_password'];
    }

    protected function newPasswordRule(?User $user = null): Password
    {
        if ($user && $this->isStaffAccount($user)) {
            return Password::default();
        }

        $rule = Password::min(8);

        return app()->isProduction() ? $rule->uncompromised() : $rule;
    }

    private function isStaffAccount(User $user): bool
    {
        // Suspended staff can still reset a password, even while panel access is disabled.
        return $user->roles()->where('name', '<>', (string) (config('shopper.admin.roles.user') ?: 'user'))->exists()
            || $user->checkPermissionTo('access_dashboard');
    }
}
