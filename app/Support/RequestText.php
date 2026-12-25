<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Request;

/**
 * A request value as text. What a visitor sends as an array or object
 * (`?sort[]=x`, `{"email": []}`) reads as absent, so validation answers it;
 * a (string) cast of it is an error 500.
 */
final class RequestText
{
    public static function of(Request $request, string $key, string $default = ''): string
    {
        $value = $request->input($key);

        return is_string($value) ? $value : $default;
    }
}
