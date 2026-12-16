<?php

declare(strict_types=1);

$komerceEnabled = env('KOMERCE_ENABLED');

/*
 * Komerce issues independent credentials for Payment, Shipping Cost, Shipping
 * Delivery, and QRISLY. A key from one product must never authenticate another
 * product, so every integration reads only its dedicated environment variable.
 */
$paymentApiKey = trim((string) env('KOMERCE_PAYMENT_API_KEY', ''));
$shippingCostApiKey = trim((string) env('KOMERCE_SHIPPING_COST_API_KEY', ''));
$shippingDeliveryApiKey = trim((string) env('KOMERCE_SHIPPING_DELIVERY_API_KEY', ''));
/*
 * QRISLY is opt-in: leave KOMERCE_QRISLY_API_KEY empty to skip the QRISLY product
 * and keep using Payment API QRIS instead. Do not fall back to the Payment key.
 */
$qrislyApiKey = trim((string) env('KOMERCE_QRISLY_API_KEY', ''));

/*
 * Environment selection: KOMERCE_SANDBOX defaults to true outside production
 * and false when APP_ENV=production. Explicit *_BASE_URL env vars still override.
 */
$komerceSandbox = env('KOMERCE_SANDBOX');
$isSandbox = $komerceSandbox === null || trim((string) $komerceSandbox) === ''
    ? env('APP_ENV') !== 'production'
    : filter_var($komerceSandbox, FILTER_VALIDATE_BOOLEAN);

$defaultPaymentBaseUrl = $isSandbox
    ? 'https://api-sandbox.collaborator.komerce.id/user'
    : 'https://api.collaborator.komerce.id/user';
$defaultDeliveryBaseUrl = $isSandbox
    ? 'https://api-sandbox.collaborator.komerce.id'
    : 'https://api.collaborator.komerce.id';

$envOrDefault = static function (string $key, ?string $default): ?string {
    $value = env($key);

    if ($value === null || trim((string) $value) === '') {
        return $default;
    }

    return trim((string) $value);
};

$webhookSecret = trim((string) env('KOMERCE_WEBHOOK_SECRET', ''));
if ($webhookSecret === '') {
    $appKey = trim((string) env('APP_KEY', ''));
    if ($appKey !== '') {
        $webhookSecret = hash_hmac('sha256', 'komerce-webhook', $appKey);
    }
}

return [
    'sandbox' => $isSandbox,

    'payment_api_key' => $paymentApiKey,

    'shipping_cost_api_key' => $shippingCostApiKey,

    'shipping_delivery_api_key' => $shippingDeliveryApiKey,

    'qrisly_api_key' => $qrislyApiKey,

    /*
     * Merchant QRIS template id from Collaborator upload-qris.
     * Required together with qrisly_api_key for Komerce::qrislyEnabled().
     */
    'qrisly_qris_id' => trim((string) env('KOMERCE_QRISLY_QRIS_ID', '')),

    'qrisly_base_url' => $envOrDefault(
        'KOMERCE_QRISLY_BASE_URL',
        $envOrDefault('KOMERCE_PAYMENT_BASE_URL', $defaultPaymentBaseUrl),
    ),

    'qrisly_unique_amount' => filter_var(env('KOMERCE_QRISLY_UNIQUE_AMOUNT', true), FILTER_VALIDATE_BOOLEAN),

    /*
     * Master switch for the Komerce collaborator integration (payment + RajaOngkir).
     * Leave KOMERCE_ENABLED unset to auto-detect: each service is considered
     * ready only when its own required credentials are filled in. Set
     * KOMERCE_ENABLED=false to force it off even when keys are present
     * (mirrors PAYMENT_STRIPE_ENABLED). `null` here means "auto-detect from
     * service credentials" (resolved by AppIntegrationsKomerceKomerce).
     */
    'enabled' => $komerceEnabled === null
        ? null
        : filter_var($komerceEnabled, FILTER_VALIDATE_BOOLEAN),

    'payment_base_url' => $envOrDefault('KOMERCE_PAYMENT_BASE_URL', $defaultPaymentBaseUrl),

    'rajaongkir' => [
        'cost_base_url' => $envOrDefault('RAJAONGKIR_COST_BASE_URL', 'https://rajaongkir.komerce.id'),
        'delivery_base_url' => $envOrDefault('RAJAONGKIR_DELIVERY_BASE_URL', $defaultDeliveryBaseUrl),
    ],

    /*
    | Optional manual override. Leave empty (default) so the courier set comes
    | from the provider via `komerce:sync-carriers` (RajaOngkir Cost + Komerce
    | Delivery responses) instead of a hand-typed list.
    */
    'couriers' => array_values(array_filter(array_map('trim', explode(',', (string) env('RAJAONGKIR_COURIERS', ''))))),

    /*
    | Reference route used by `komerce:sync-carriers` to ask the provider which
    | couriers are active for this account. Origin is the default warehouse.
    */
    'sync' => [
        'destination_id' => (int) env('KOMERCE_SYNC_DESTINATION_ID', 17601), // GAMBIR, JAKARTA PUSAT
        'destination_pin_point' => env('KOMERCE_SYNC_DESTINATION_PIN_POINT', '-6.1754,106.8272'),
        'weight_grams' => max(1, (int) env('KOMERCE_SYNC_WEIGHT_GRAMS', 1000)),
        'item_value' => max(0, (int) env('KOMERCE_SYNC_ITEM_VALUE', 100000)),
    ],

    /*
    | Collaborator plan facts. The tier itself is inferred at runtime by
    | KomerceCapabilities; these are the published quotas per tier plus an
    | optional explicit override for the Shipping Cost daily quota.
    */
    'plan' => [
        'quotas' => [
            'starter' => (int) env('KOMERCE_PLAN_STARTER_QUOTA', 100),
            'pro' => (int) env('KOMERCE_PLAN_PRO_QUOTA', 20000),
        ],
        'shipping_cost_daily_quota' => (int) env('KOMERCE_SHIPPING_COST_DAILY_QUOTA', 0),
    ],

    'webhook_secret' => $webhookSecret,

    // Callbacks accepted per minute and sender address, for each webhook on its own.
    'webhook_per_minute' => (int) env('KOMERCE_WEBHOOK_PER_MINUTE', 600),

    'pickup_vehicle' => env('KOMERCE_PICKUP_VEHICLE', 'Motor'),

    'pickup_time' => env('KOMERCE_PICKUP_TIME', '10:00'),

    'timeout' => (int) env('KOMERCE_TIMEOUT', 30),

    'shipping_cost_tolerance_amount' => max(0, (int) env('KOMERCE_SHIPPING_COST_TOLERANCE_AMOUNT', 0)),

    'shipping_cost_tolerance_percent' => max(0.0, (float) env('KOMERCE_SHIPPING_COST_TOLERANCE_PERCENT', 0)),

    /*
     * Payment API VA expiry_duration in seconds. Official create example uses
     * 86400; documented VA minimum is 3600. QRIS Payment expiry is provider-fixed.
     */
    'payment_expiry_duration' => max(3600, (int) env('KOMERCE_PAYMENT_EXPIRY_DURATION', 86400)),

    /*
     * Operational flags read by `komerce:uat` so `php artisan config:cache`
     * preserves them instead of reading null from env() at runtime.
     */
    'uat' => [
        'backup_disk' => env('BACKUP_DISK'),
        'db_backup_path' => env('DB_BACKUP_PATH'),
        'sentry_dsn' => env('SENTRY_LARAVEL_DSN'),
        'nightwatch_enabled' => filter_var(env('NIGHTWATCH_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    ],
];
