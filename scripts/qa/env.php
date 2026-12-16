<?php

declare(strict_types=1);

/*
 * Set or copy values in a .env file. Values are never printed.
 *
 *   php scripts/qa/env.php <target> set KEY=VALUE [KEY=VALUE ...]
 *   php scripts/qa/env.php <target> copy <source> KEY [KEY ...]
 *
 * A key replaces its own line, or its commented-out line, and is appended
 * otherwise. Dotenv keeps the first definition of a key, so appending a
 * second one would change nothing.
 */

$target = $argv[1] ?? '';
$mode = $argv[2] ?? '';
$args = array_slice($argv, 3);

if (! is_file($target) || ! in_array($mode, ['set', 'copy'], true)) {
    fwrite(STDERR, "usage: env.php <target> set KEY=VALUE... | copy <source> KEY...\n");
    exit(2);
}

$pairs = [];

if ($mode === 'copy') {
    $source = (string) array_shift($args);

    if (! is_file($source)) {
        fwrite(STDERR, "source {$source} not found\n");
        exit(1);
    }

    $have = [];

    foreach (file($source, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if (preg_match('/^([A-Z0-9_]+)=(.*)$/', $line, $m) === 1) {
            $have[$m[1]] = $m[2];
        }
    }

    foreach ($args as $key) {
        if (($have[$key] ?? '') === '') {
            echo "{$key} skipped (empty in source)\n";

            continue;
        }

        $pairs[$key] = $have[$key];
    }
} else {
    foreach ($args as $arg) {
        [$key, $value] = array_pad(explode('=', $arg, 2), 2, '');
        $pairs[$key] = $value;
    }
}

$lines = file($target, FILE_IGNORE_NEW_LINES) ?: [];

foreach ($pairs as $key => $value) {
    $at = null;

    foreach (['/^'.preg_quote($key, '/').'=/', '/^#\s*'.preg_quote($key, '/').'=/'] as $pattern) {
        foreach ($lines as $i => $line) {
            if (preg_match($pattern, $line) === 1) {
                $at = $i;

                break 2;
            }
        }
    }

    if ($at === null) {
        $lines[] = "{$key}={$value}";
    } else {
        $lines[$at] = "{$key}={$value}";
    }

    echo "{$key} set\n";
}

file_put_contents($target, implode("\n", $lines)."\n");
