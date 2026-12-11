<?php

declare(strict_types=1);

namespace Tests\Unit\Config;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A site served over https sends its session and XSRF cookies with the Secure
 * flag even when SESSION_SECURE_COOKIE is not set (D-L5-5).
 */
final class SessionCookieSecurityTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $saved = [];

    protected function tearDown(): void
    {
        foreach ($this->saved as $key => $value) {
            $this->setEnv($key, $value === false ? null : $value);
        }

        parent::tearDown();
    }

    private function setEnv(string $key, ?string $value): void
    {
        $this->saved[$key] ??= getenv($key);

        if ($value === null) {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);
        } else {
            putenv("{$key}={$value}");
            $_ENV[$key] = $_SERVER[$key] = $value;
        }
    }

    /** @return array<string, array{?string, ?string, bool}> */
    public static function cases(): array
    {
        return [
            'https site, flag unset' => ['https://oceanmall.example', null, true],
            'http site, flag unset' => ['http://127.0.0.1:8000', null, false],
            'https site, flag off on purpose' => ['https://oceanmall.example', 'false', false],
            'http site, flag on' => ['http://127.0.0.1:8000', 'true', true],
        ];
    }

    #[DataProvider('cases')]
    public function test_secure_cookie_follows_the_site_scheme_unless_set(?string $appUrl, ?string $flag, bool $secure): void
    {
        $this->setEnv('APP_URL', $appUrl);
        $this->setEnv('SESSION_SECURE_COOKIE', $flag);

        $config = require config_path('session.php');

        $this->assertSame($secure, (bool) $config['secure']);
    }
}
