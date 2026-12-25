<?php

declare(strict_types=1);

use App\Support\DemoAccounts;

return [

    /*
    |--------------------------------------------------------------------------
    | Boost Master Switch
    |--------------------------------------------------------------------------
    |
    | Laravel Boost (a development package) adds POST /_boost/browser-logs,
    | which writes what any visitor sends into the log. A shared host such as
    | staging runs APP_ENV=local with the development packages installed: it
    | stays off, whatever BOOST_ENABLED says, unless APP_URL is a local
    | development host.
    |
    */

    'enabled' => env('BOOST_ENABLED', true) && DemoAccounts::isLocalHost((string) env('APP_URL')),

];
