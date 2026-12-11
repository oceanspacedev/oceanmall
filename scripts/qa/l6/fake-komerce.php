<?php

declare(strict_types=1);

/*
 * Stand-in for the Komerce Payment API and QRISLY, for the L6 concurrency
 * probes. Run it with PHP's built-in server:
 *
 *   L6_FAKE_DIR=<state dir> PHP_CLI_SERVER_WORKERS=8 php -S 127.0.0.1:8169 scripts/qa/l6/fake-komerce.php
 *
 * Every charge lives in <state dir>/charges.json, shared by all requests and
 * by the probe scripts, so a charge paid by "the customer" (POST /_l6/pay/<id>)
 * reads paid to every process that asks, like the real provider.
 *
 * Gates hold one call open, which is how a probe replays a model step order:
 * while <state dir>/gate.<op>.<id> exists, every <op> call for <id> adds a line
 * to arrived.<op>.<id> and waits; deleting the gate file lets them answer. <op> is
 * create | status | cancel | qr-create | qr-status.
 *
 * calls.log records each call (time, op, id, answer). Request headers, which
 * carry the API key, are never read or written.
 */

$dir = rtrim((string) getenv('L6_FAKE_DIR'), '/');
if ($dir === '' || ! is_dir($dir)) {
    http_response_code(500);
    echo json_encode(['message' => 'L6_FAKE_DIR is not a directory']);

    return true;
}

$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$body = json_decode((string) file_get_contents('php://input'), true);
$body = is_array($body) ? $body : [];

/** @return array<string, mixed> */
function l6_with_charges(string $dir, callable $change): array
{
    $file = $dir.'/charges.json';
    $handle = fopen($file, 'c+');
    flock($handle, LOCK_EX);
    $raw = stream_get_contents($handle);
    $charges = json_decode($raw !== '' && $raw !== false ? $raw : '{}', true) ?: [];
    $result = $change($charges);
    ftruncate($handle, 0);
    rewind($handle);
    fwrite($handle, json_encode($charges, JSON_PRETTY_PRINT));
    fflush($handle);
    flock($handle, LOCK_UN);
    fclose($handle);

    return is_array($result) ? $result : [];
}

function l6_log(string $dir, string $op, string $id, string $answer): void
{
    $line = sprintf("%s\t%d\t%s\t%s\t%s\n", date('H:i:s').substr((string) microtime(), 1, 4), getmypid(), $op, $id, $answer);
    file_put_contents($dir.'/calls.log', $line, FILE_APPEND | LOCK_EX);
}

function l6_gate(string $dir, string $op, string $id): void
{
    $gate = "{$dir}/gate.{$op}.{$id}";
    if (! is_file($gate)) {
        return;
    }
    file_put_contents("{$dir}/arrived.{$op}.{$id}", getmypid()."\n", FILE_APPEND | LOCK_EX);
    $until = microtime(true) + 120;
    while (is_file($gate) && microtime(true) < $until) {
        usleep(20_000);
        clearstatcache(true, $gate);
    }
}

function l6_json(int $status, array $payload): bool
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($payload);

    return true;
}

function l6_expiry(): string
{
    $seconds = (int) (getenv('L6_FAKE_EXPIRY_SECONDS') ?: 86400);

    return date('Y-m-d H:i:s', time() + $seconds);
}

// Control endpoints for the probe scripts: the customer and the clock.
if (preg_match('#^/_l6/(pay|expire)/([^/]+)$#', $path, $m) === 1) {
    $state = $m[1] === 'pay' ? 'PAID' : 'EXPIRED';
    $out = l6_with_charges($dir, static function (array &$charges) use ($m, $state): array {
        $id = $m[2];
        if (($charges[$id]['status'] ?? null) !== 'PENDING') {
            return ['ok' => false, 'status' => $charges[$id]['status'] ?? 'NONE'];
        }
        $charges[$id]['status'] = $state;

        return ['ok' => true, 'status' => $state];
    });
    l6_log($dir, $m[1], $m[2], $out['status']);

    return l6_json($out['ok'] ? 200 : 409, $out);
}

if ($path === '/_l6/state') {
    return l6_json(200, l6_with_charges($dir, static fn (array &$charges): array => $charges));
}

// Payment API (base .../user, endpoints /api/v1/user/...).
if (str_ends_with($path, '/api/v1/user/methods')) {
    return l6_json(200, ['meta' => ['code' => 200, 'status' => 'success'], 'data' => [
        ['payment_type' => 'va', 'display_name' => 'Bank Central Asia', 'bank_code' => 'BCA', 'logo_url' => '', 'min_amount' => 10000, 'max_amount' => 999999999],
        ['payment_type' => 'va', 'display_name' => 'Bank Rakyat Indonesia', 'bank_code' => 'BRI', 'logo_url' => '', 'min_amount' => 10000, 'max_amount' => 999999999],
        ['payment_type' => 'qris', 'display_name' => 'QRIS', 'bank_code' => '', 'logo_url' => '', 'min_amount' => 1000, 'max_amount' => 10000000],
    ]]);
}

if ($method === 'POST' && str_ends_with($path, '/api/v1/user/payment/create')) {
    $id = l6_with_charges($dir, static function (array &$charges) use ($body): array {
        $id = 'L6PAY-'.(count($charges) + 1).'-'.substr(bin2hex(random_bytes(3)), 0, 6);
        $charges[$id] = [
            'status' => 'PENDING',
            'amount' => (int) ($body['amount'] ?? 0),
            'payment_type' => (string) ($body['payment_type'] ?? 'bank_transfer'),
            'order_id' => (string) ($body['order_id'] ?? ''),
            'kind' => 'payment_api',
        ];

        return ['id' => $id];
    })['id'];
    l6_gate($dir, 'create', 'any');
    l6_log($dir, 'create', $id, 'PENDING');
    $isQris = ($body['payment_type'] ?? '') === 'qris';

    return l6_json(200, ['success' => true, 'data' => array_filter([
        'payment_id' => $id,
        'virtual_account_number' => $isQris ? null : '8808'.random_int(100000000000, 999999999999),
        'bank_code' => $isQris ? null : (string) ($body['channel_code'] ?? 'BCA'),
        'qris_string' => $isQris ? '00020101021226640013ID.L6.FAKE.QRIS' : null,
        'expiry_date' => l6_expiry(),
        'amount' => (int) ($body['amount'] ?? 0),
    ], static fn ($v) => $v !== null)]);
}

if (preg_match('#/api/v1/user/payment/status/([^/]+)$#', $path, $m) === 1) {
    $id = rawurldecode($m[1]);
    l6_gate($dir, 'status', $id);
    $charge = l6_with_charges($dir, static fn (array &$charges): array => $charges[$id] ?? []);
    if ($charge === []) {
        l6_log($dir, 'status', $id, '404');

        return l6_json(404, ['success' => false, 'message' => 'payment not found']);
    }
    l6_log($dir, 'status', $id, $charge['status']);

    return l6_json(200, ['success' => true, 'data' => [
        'payment_id' => $id,
        'status' => $charge['status'],
        'amount' => $charge['amount'],
    ]]);
}

if ($method === 'POST' && str_ends_with($path, '/api/v1/user/payment/cancel')) {
    $id = (string) ($body['payment_id'] ?? '');
    l6_gate($dir, 'cancel', $id);
    $out = l6_with_charges($dir, static function (array &$charges) use ($id): array {
        $status = $charges[$id]['status'] ?? 'NONE';
        if ($status !== 'PENDING') {
            return ['ok' => false, 'status' => $status];
        }
        $charges[$id]['status'] = 'CANCELLED';

        return ['ok' => true, 'status' => 'CANCELLED'];
    });
    l6_log($dir, 'cancel', $id, $out['ok'] ? 'CANCELLED' : '400 '.$out['status']);

    return $out['ok']
        ? l6_json(200, ['success' => true, 'data' => ['payment_id' => $id, 'status' => 'CANCELLED']])
        : l6_json(400, ['success' => false, 'message' => 'payment cannot be cancelled: '.$out['status']]);
}

// QRISLY (base .../user, endpoints /api/v1/qrisly/...). History ids are numeric.
if ($method === 'POST' && str_ends_with($path, '/api/v1/qrisly/generate-qris')) {
    $id = l6_with_charges($dir, static function (array &$charges) use ($body): array {
        $id = (string) (90000 + count($charges) + 1);
        $charges[$id] = [
            'status' => 'PENDING',
            'amount' => (int) ($body['amount'] ?? 0) + 1,
            'payment_type' => 'qris',
            'kind' => 'qrisly',
        ];

        return ['id' => $id];
    })['id'];
    l6_gate($dir, 'qr-create', 'any');
    l6_log($dir, 'qr-create', $id, 'PENDING');
    $charge = l6_with_charges($dir, static fn (array &$charges): array => $charges[$id]);

    return l6_json(200, ['success' => true, 'data' => [
        'history_id' => (int) $id,
        'qris_string' => '000201010212L6QRISLY'.$id,
        'final_amount' => $charge['amount'],
        'expiry_time' => l6_expiry(),
    ]]);
}

if (preg_match('#/api/v1/qrisly/payment-status/([^/]+)$#', $path, $m) === 1) {
    $id = rawurldecode($m[1]);
    l6_gate($dir, 'qr-status', $id);
    $charge = l6_with_charges($dir, static fn (array &$charges): array => $charges[$id] ?? []);
    if ($charge === []) {
        l6_log($dir, 'qr-status', $id, '404');

        return l6_json(404, ['meta' => ['code' => 404, 'status' => 'failed', 'message' => 'not found']]);
    }
    l6_log($dir, 'qr-status', $id, $charge['status']);

    return l6_json(200, ['data' => [
        'history_id' => (int) $id,
        'payment_status' => strtolower($charge['status']) === 'pending' ? 'unpaid' : strtolower($charge['status']),
        'amount' => $charge['amount'],
        'final_amount' => $charge['amount'],
    ]]);
}

l6_log($dir, 'unknown', $method.' '.$path, '404');

return l6_json(404, ['success' => false, 'message' => 'unknown fake endpoint']);
