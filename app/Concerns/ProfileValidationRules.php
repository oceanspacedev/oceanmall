<?php

declare(strict_types=1);

namespace App\Concerns;

use App\Models\User;
use Closure;
use Illuminate\Validation\Rule;
use Shopper\Core\Enum\GenderType;

trait ProfileValidationRules
{
    /**
     * Get the validation rules used to validate user profiles.
     *
     * @return array<string, array<int, \Illuminate\Contracts\Validation\Rule|array<mixed>|string>>
     */
    protected function profileRules(?int $userId = null): array
    {
        return [
            'first_name' => $this->nameRules(),
            'last_name' => $this->nameRules(),
            'gender' => ['nullable', Rule::enum(GenderType::class)],
            'email' => $this->emailRules($userId),
            'phone_number' => $this->phoneRules(),
        ];
    }

    /**
     * Optional phone number, the same check the mobile app does before it sends:
     * 8 to 15 digits, spaces, dashes and parentheses ignored, optional leading +.
     *
     * @return array<int, Closure|string>
     */
    protected function phoneRules(): array
    {
        return ['nullable', 'string', 'max:20', static function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value) || trim($value) === '') {
                return;
            }

            if (preg_match('/^\+?\d{8,15}$/', (string) preg_replace('/[\s\-()]/', '', trim($value))) !== 1) {
                $fail('Nomor HP tidak valid.');
            }
        }];
    }

    /**
     * Get the validation rules used to validate user names.
     *
     * @return array<int, \Illuminate\Contracts\Validation\Rule|array<mixed>|string>
     */
    protected function nameRules(): array
    {
        return ['required', 'string', 'max:255'];
    }

    /**
     * Get the validation rules used to validate user emails.
     *
     * @return array<int, \Illuminate\Contracts\Validation\Rule|array<mixed>|string>
     */
    protected function emailRules(?int $userId = null): array
    {
        // The DNS check confirms the email domain really exists, but it needs
        // network access and rejects reserved domains such as example.com, so
        // it is skipped while running the test suite.
        $emailRule = app()->runningUnitTests() ? 'email:rfc' : 'email:rfc,dns';

        return [
            'required',
            'string',
            $emailRule,
            'max:255',
            $userId === null
                ? Rule::unique(User::class)
                : Rule::unique(User::class)->ignore($userId),
        ];
    }
}
