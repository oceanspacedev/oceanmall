<?php

namespace Tests\Feature\Komerce;

use App\Integrations\Komerce\Komerce;
use Illuminate\Support\Facades\Config;
use Tests\TestCase;

class KomerceConfigTest extends TestCase
{
    public function test_legacy_general_api_key_is_not_a_service_fallback()
    {
        Config::set('komerce.api_key', 'general-secret-key');
        Config::set('komerce.payment_api_key', '');
        Config::set('komerce.shipping_cost_api_key', '');
        Config::set('komerce.shipping_delivery_api_key', '');

        $this->assertFalse(Komerce::paymentEnabled());
        $this->assertFalse(Komerce::shippingCostEnabled());
        $this->assertFalse(Komerce::shippingDeliveryEnabled());
        $this->assertFalse(Komerce::enabled());
    }

    public function test_komerce_enabled_helper_evaluates_correctly()
    {
        Config::set('komerce.enabled', null);
        Config::set('komerce.payment_api_key', 'some-key');

        $this->assertTrue(Komerce::enabled());

        Config::set('komerce.payment_api_key', '');
        Config::set('komerce.shipping_cost_api_key', '');
        $this->assertFalse(Komerce::enabled());
    }

    public function test_service_readiness_is_isolated_by_dedicated_key(): void
    {
        Config::set('komerce.enabled', null);
        Config::set('komerce.shipping_cost_api_key', 'cost-key');

        $this->assertTrue(Komerce::shippingCostEnabled());
        $this->assertFalse(Komerce::paymentEnabled());
        $this->assertFalse(Komerce::shippingDeliveryEnabled());
        $this->assertTrue(Komerce::enabled());
    }

    public function test_qrisly_enabled_helper_evaluates_correctly()
    {
        Config::set('komerce.qrisly_api_key', 'qris-api-key');
        Config::set('komerce.qrisly_qris_id', 'qris-id-123');

        $this->assertTrue(Komerce::qrislyEnabled());

        Config::set('komerce.qrisly_qris_id', '');

        $this->assertFalse(Komerce::qrislyEnabled());
    }

    public function test_sandbox_flag_and_app_env_resolve_base_urls_automatically(): void
    {
        $sandboxConfig = $this->loadKomerceConfigWithEnv([
            'APP_ENV' => 'staging',
            'KOMERCE_SANDBOX' => null,
            'KOMERCE_PAYMENT_BASE_URL' => null,
            'RAJAONGKIR_DELIVERY_BASE_URL' => null,
            'KOMERCE_QRISLY_BASE_URL' => null,
        ]);

        $this->assertTrue($sandboxConfig['sandbox']);
        $this->assertSame('https://api-sandbox.collaborator.komerce.id/user', $sandboxConfig['payment_base_url']);
        $this->assertSame('https://api-sandbox.collaborator.komerce.id/user', $sandboxConfig['qrisly_base_url']);
        $this->assertSame('https://api-sandbox.collaborator.komerce.id', $sandboxConfig['rajaongkir']['delivery_base_url']);
        $this->assertSame('https://rajaongkir.komerce.id', $sandboxConfig['rajaongkir']['cost_base_url']);

        $prodConfig = $this->loadKomerceConfigWithEnv([
            'APP_ENV' => 'production',
            'KOMERCE_SANDBOX' => null,
            'KOMERCE_PAYMENT_BASE_URL' => null,
            'RAJAONGKIR_DELIVERY_BASE_URL' => null,
            'KOMERCE_QRISLY_BASE_URL' => null,
        ]);

        $this->assertFalse($prodConfig['sandbox']);
        $this->assertSame('https://api.collaborator.komerce.id/user', $prodConfig['payment_base_url']);
        $this->assertSame('https://api.collaborator.komerce.id/user', $prodConfig['qrisly_base_url']);
        $this->assertSame('https://api.collaborator.komerce.id', $prodConfig['rajaongkir']['delivery_base_url']);

        $forcedSandboxInProd = $this->loadKomerceConfigWithEnv([
            'APP_ENV' => 'production',
            'KOMERCE_SANDBOX' => 'true',
            'KOMERCE_PAYMENT_BASE_URL' => null,
            'RAJAONGKIR_DELIVERY_BASE_URL' => null,
        ]);

        $this->assertTrue($forcedSandboxInProd['sandbox']);
        $this->assertSame('https://api-sandbox.collaborator.komerce.id/user', $forcedSandboxInProd['payment_base_url']);
        $this->assertSame('https://api-sandbox.collaborator.komerce.id', $forcedSandboxInProd['rajaongkir']['delivery_base_url']);
    }

    public function test_webhook_secret_defaults_from_app_key_when_omitted_and_honors_override(): void
    {
        $derived = $this->loadKomerceConfigWithEnv([
            'APP_KEY' => 'base64:dGVzdC1hcHAta2V5LTEyMzQ1Njc4OTAxMjM0NTY=',
            'KOMERCE_WEBHOOK_SECRET' => '',
        ]);

        $this->assertSame(
            hash_hmac('sha256', 'komerce-webhook', 'base64:dGVzdC1hcHAta2V5LTEyMzQ1Njc4OTAxMjM0NTY='),
            $derived['webhook_secret'],
        );

        $overridden = $this->loadKomerceConfigWithEnv([
            'APP_KEY' => 'base64:dGVzdC1hcHAta2V5LTEyMzQ1Njc4OTAxMjM0NTY=',
            'KOMERCE_WEBHOOK_SECRET' => 'explicit-secret',
        ]);

        $this->assertSame('explicit-secret', $overridden['webhook_secret']);

        $withoutAppKey = $this->loadKomerceConfigWithEnv([
            'APP_KEY' => '',
            'KOMERCE_WEBHOOK_SECRET' => '',
        ]);

        $this->assertSame('', $withoutAppKey['webhook_secret']);
    }

    /**
     * @param  array<string, string|null>  $overrides
     * @return array<string, mixed>
     */
    private function loadKomerceConfigWithEnv(array $overrides): array
    {
        $previous = [];

        foreach ($overrides as $key => $value) {
            $previous[$key] = [
                'env' => array_key_exists($key, $_ENV) ? $_ENV[$key] : null,
                'server' => array_key_exists($key, $_SERVER) ? $_SERVER[$key] : null,
                'getenv' => getenv($key),
            ];

            if ($value === null) {
                unset($_ENV[$key], $_SERVER[$key]);
                putenv($key);
            } else {
                $_ENV[$key] = $_SERVER[$key] = $value;
                putenv("{$key}={$value}");
            }
        }

        try {
            return require app_path('Integrations/Komerce/config/komerce.php');
        } finally {
            foreach ($previous as $key => $saved) {
                if ($saved['env'] === null) {
                    unset($_ENV[$key]);
                } else {
                    $_ENV[$key] = $saved['env'];
                }

                if ($saved['server'] === null) {
                    unset($_SERVER[$key]);
                } else {
                    $_SERVER[$key] = $saved['server'];
                }

                if ($saved['getenv'] === false) {
                    putenv($key);
                } else {
                    putenv("{$key}={$saved['getenv']}");
                }
            }
        }
    }
}
