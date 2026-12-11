<?php

declare(strict_types=1);

/**
 * Lane L5: search every commit reachable from any ref for committed secrets.
 * Prints "<commit> <path> <kind>" per finding and NEVER the matched value.
 *
 *   php scripts/qa/l5-secret-scan.php
 */
chdir(__DIR__.'/../..');

$patterns = [
    'laravel-app-key' => '~APP_KEY=base64:[A-Za-z0-9+/=]{30,}~',
    'private-key' => '~-----BEGIN ([A-Z]+ )?PRIVATE KEY-----~',
    'aws-access-key' => '~AKIA[0-9A-Z]{16}~',
    'stripe-key' => '~(sk|rk)_(live|test)_[0-9A-Za-z]{16,}~',
    'xendit-key' => '~xnd_(production|development)_[0-9A-Za-z]{20,}~',
    'midtrans-key' => '~(SB-)?Mid-(server|client)-[0-9A-Za-z_-]{16,}~',
    'google-api-key' => '~AIza[0-9A-Za-z_-]{35}~',
    'github-token' => '~gh[pousr]_[0-9A-Za-z]{30,}~',
    'slack-token' => '~xox[abpr]-[0-9A-Za-z-]{10,}~',
    'sentry-token' => '~sntrys_[0-9A-Za-z_=]{20,}~',
    'bearer-token-literal' => '~Bearer [0-9]+\|[A-Za-z0-9]{40,}~',
    'env-secret-assignment' => '~^\+\s*(KOMERCE_[A-Z_]*(KEY|SECRET|QRIS_ID)|RAJAONGKIR_[A-Z_]*KEY|[A-Z_]*(SECRET|PASSWORD|TOKEN|API_KEY|SERVER_KEY|CLIENT_KEY))=(?!null\b|""|\'\'|\$|\{|<|your|xxx|change|secret\b|password\b)[^\s#]{8,}~',
];
$credentialFile = '~(^|/)(\.env(\.[a-z]+)?|[^/]+\.(jks|keystore|p12|pem|p8|mobileprovision)|google-services\.json|GoogleService-Info\.plist|credentials\.json|service-account[^/]*\.json)$~';

$seen = [];
$report = static function (string $line) use (&$seen): void {
    if (! isset($seen[$line])) {
        $seen[$line] = true;
        echo $line, PHP_EOL;
    }
};

$log = popen('git log --all --format="@@COMMIT %h" -p --no-color --unified=0', 'r');
$commit = $path = '';
while (($line = fgets($log)) !== false) {
    if (str_starts_with($line, '@@COMMIT ')) {
        $commit = trim(substr($line, 9));
    } elseif (str_starts_with($line, '+++ b/')) {
        $path = rtrim(substr($line, 6));
    } elseif (str_starts_with($line, '+') && ! str_starts_with($line, '+++')) {
        foreach ($patterns as $kind => $regex) {
            if (preg_match($regex, $line) === 1) {
                $report("{$commit} {$path} {$kind}");
            }
        }
    }
}
pclose($log);

$names = popen('git log --all --name-only --format="@@COMMIT %h"', 'r');
while (($line = fgets($names)) !== false) {
    $line = rtrim($line);
    if (str_starts_with($line, '@@COMMIT ')) {
        $commit = substr($line, 9);
    } elseif ($line !== '' && preg_match($credentialFile, $line) === 1 && ! str_ends_with($line, '.env.example')) {
        $report("{$commit} {$line} credential-file");
    }
}
pclose($names);
