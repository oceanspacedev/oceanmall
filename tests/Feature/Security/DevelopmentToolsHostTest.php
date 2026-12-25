<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Inertia DevTools serves every recorded request (page props, form input,
 * two-factor secrets) to anyone, and Laravel Boost logs what anyone posts.
 * Both switch themselves on for APP_ENV=local, which staging uses too: they
 * must run on a developer's own machine only.
 */
final class DevelopmentToolsHostTest extends TestCase
{
    /** @return array<string, array{string, string, bool, bool}> */
    public static function hosts(): array
    {
        return [
            'developer machine' => ['local', 'http://localhost:8000', true, true],
            'shared staging with APP_ENV=local' => ['local', 'https://staging-mall.oceanspace.co.id', false, false],
            'production' => ['production', 'https://oceanmall.id', false, false],
            'no APP_URL' => ['local', '', false, false],
        ];
    }

    #[DataProvider('hosts')]
    public function test_development_tools_run_only_on_a_local_host(string $env, string $url, bool $devtools, bool $boost): void
    {
        $before = [$_SERVER, $_ENV];

        foreach (['APP_ENV' => $env, 'APP_URL' => $url] as $name => $value) {
            $_SERVER[$name] = $_ENV[$name] = $value;
        }

        try {
            $this->assertSame($devtools, (require config_path('inertia.php'))['devtools']['enabled']);
            $this->assertSame($boost, (require config_path('boost.php'))['enabled']);
        } finally {
            [$_SERVER, $_ENV] = $before;
        }
    }
}
