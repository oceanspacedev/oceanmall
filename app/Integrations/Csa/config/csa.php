<?php

declare(strict_types=1);

$csaEnabled = env('CSA_ENABLED');

return [
    /*
    |--------------------------------------------------------------------------
    | Master Switch
    |--------------------------------------------------------------------------
    |
    | Leave CSA_ENABLED unset to auto-detect: CSA activates once both
    | CSA_BASE_URL and CSA_SECRET_KEY are filled. Set CSA_ENABLED=false to
    | force it off even when credentials exist.
    |
    */
    'enabled' => $csaEnabled === null
        ? null
        : filter_var($csaEnabled, FILTER_VALIDATE_BOOLEAN),

    'base_url' => rtrim(trim((string) env('CSA_BASE_URL', '')), '/'),

    'secret_key' => trim((string) env('CSA_SECRET_KEY', '')),

    'timeout' => max(5, (int) env('CSA_TIMEOUT', 30)),

    /*
    |--------------------------------------------------------------------------
    | Endpoint Paths (relative to CSA_BASE_URL)
    |--------------------------------------------------------------------------
    */
    'endpoints' => [
        'bjual_x' => '/'.ltrim(trim((string) env('CSA_BJUAL_PATH', '/bjual_x')), '/'),
        'bso_x' => '/'.ltrim(trim((string) env('CSA_BSO_PATH', '/bso_x')), '/'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Default Posting Behaviour (overridable from cPanel CSA Configurator)
    |--------------------------------------------------------------------------
    |
    | api_type: 'bjual_x' (direct sale) or 'bso_x' (sales order + optional DP)
    | trigger:  'on_created' (OrderCreated, bso_x only), 'on_paid' (OrderPaid),
    |           'on_completed' (OrderCompleted), or 'manual'
    |
    */
    'api_type' => trim((string) env('CSA_API_TYPE', 'bjual_x')) ?: 'bjual_x',

    'trigger' => trim((string) env('CSA_TRIGGER', 'on_paid')) ?: 'on_paid',

    'auto_cancel' => filter_var(env('CSA_AUTO_CANCEL', true), FILTER_VALIDATE_BOOLEAN),

    /*
    |--------------------------------------------------------------------------
    | Default CSA Field Values (overridable from cPanel CSA Configurator)
    |--------------------------------------------------------------------------
    */
    'customer_mode' => trim((string) env('CSA_CUSTOMER_MODE', 'context')) ?: 'context', // context | fixed | email | phone

    'default_customer_id' => trim((string) env('CSA_DEFAULT_CUSTOMER_ID', '')),

    'default_warehouse_id' => trim((string) env('CSA_DEFAULT_WAREHOUSE_ID', '')),

    'default_bank_code' => trim((string) env('CSA_DEFAULT_BANK_CODE', '')),

    'doc_number_prefix' => trim((string) env('CSA_DOC_NUMBER_PREFIX', '')),

    // Required on bjual_x (spec page 5); may be empty on bso_x to follow CSA Master Item UOM (spec page 9).
    'default_uom' => trim((string) env('CSA_DEFAULT_UOM', 'PCS')),

    // Leave empty to let CSA use Parameter Khusus PPN on bjual_x (bso_x reads the order's actual tax rate, 0 when untaxed).
    'ppn_percent' => env('CSA_PPN_PERCENT') === null || trim((string) env('CSA_PPN_PERCENT', '')) === ''
        ? null
        : (float) env('CSA_PPN_PERCENT'),

    'include_shipping' => filter_var(env('CSA_INCLUDE_SHIPPING', true), FILTER_VALIDATE_BOOLEAN),

    // Fail fast before calling CSA when nadj/nadj2 != 0 without a mapped Master Reason code (spec pages 4 & 8).
    'require_reason_code' => filter_var(env('CSA_REQUIRE_REASON_CODE', true), FILTER_VALIDATE_BOOLEAN),

    'shipping_reason_code' => trim((string) env('CSA_SHIPPING_REASON_CODE', '')),

    'shipping_description' => trim((string) env('CSA_SHIPPING_DESCRIPTION', 'Ongkos Kirim')) ?: 'Ongkos Kirim',

    'other_fee_reason_code' => trim((string) env('CSA_OTHER_FEE_REASON_CODE', '')),

    'other_fee_description' => trim((string) env('CSA_OTHER_FEE_DESCRIPTION', 'Biaya Lainnya')) ?: 'Biaya Lainnya',

    // Spec page 10 uses `custpo` for bso_x cancel (while page 7 uses `ccustpo` for add).
    'bso_cancel_po_field' => trim((string) env('CSA_BSO_CANCEL_PO_FIELD', 'custpo')) ?: 'custpo',

    // Spec pages 4 & 8 show quoted examples for paymentInfo[].namount/namtchg while using `n*` numeric prefix;
    // keep numeric by default and toggle true via env if live CSA JSON parser requires strings.
    'payment_amount_as_string' => filter_var(env('CSA_PAYMENT_AMOUNT_AS_STRING', false), FILTER_VALIDATE_BOOLEAN),

    /*
    |--------------------------------------------------------------------------
    | Static Fallback Maps (JSON env optional; cPanel configurator takes precedence)
    |--------------------------------------------------------------------------
    | Example: CSA_BANK_MAP='{"komerce-va-bca":"BBCA1","komerce-qris":"BQRIS"}'
    | Example: CSA_WAREHOUSE_MAP='{"oceanmall-cirebon":"GDG01"}'
    */
    'bank_map' => is_array($decodedBank = json_decode((string) env('CSA_BANK_MAP', '{}'), true))
        ? $decodedBank
        : [],

    'warehouse_map' => is_array($decodedWarehouse = json_decode((string) env('CSA_WAREHOUSE_MAP', '{}'), true))
        ? $decodedWarehouse
        : [],
];
