<?php

declare(strict_types=1);

$requireTwoFactor = filter_var(
    env('SHOPPER_REQUIRE_TWO_FACTOR', env('APP_ENV') === 'production'),
    FILTER_VALIDATE_BOOLEAN,
);

return [

    /*
    |--------------------------------------------------------------------------
    | Shopper Guard
    |--------------------------------------------------------------------------
    |
    | Here you may specify which authentication guard Shopper will use while
    | authenticating users. This value should correspond with one of your
    | guards that is already present in your "auth" configuration file.
    |
    */

    'guard' => 'web',

    /*
    |--------------------------------------------------------------------------
    | Two Factor Authentication
    |--------------------------------------------------------------------------
    |
    | Enabled 2FA authentication during login on the shopper dashboard.
    |
    */

    '2fa_enabled' => filter_var(
        env('SHOPPER_ENABLED_TWO_FACTOR', $requireTwoFactor),
        FILTER_VALIDATE_BOOLEAN,
    ) || $requireTwoFactor,
    'require_two_factor' => $requireTwoFactor,

    /*
    |--------------------------------------------------------------------------
    | Password Reset
    |--------------------------------------------------------------------------
    |
    | Enable the password reset flow on the Shopper admin panel. When disabled
    | the "Forgot your password?" link will be hidden from the login page
    | and the reset password routes will not be registered.
    |
    */

    'password_reset' => true,

];
