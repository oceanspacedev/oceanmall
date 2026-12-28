<?php

declare(strict_types=1);

/*
| How much of the web server a slow provider (courier, payment, CSA) may hold.
| A web worker that waits for a provider serves nobody else, so without a cap
| one slow API stops the whole shop. See App\Support\ProviderGate.
*/
return [
    // Web requests that may wait for one provider service at the same time;
    // all services together may hold twice as many. Set it to a quarter of the
    // web workers of all servers that share the cache: then half of them always
    // serve the shop. 0 = no cap.
    'max_waiting' => max(0, (int) env('PROVIDER_MAX_WAITING', 5)),

    // Seconds one page may wait in vain for a provider service to answer reads
    // (tariff, region search, status, tracking), all tries together. A call that
    // creates or changes something keeps its provider's own timeout.
    'read_seconds' => max(1, (int) env('PROVIDER_READ_SECONDS', 10)),
];
