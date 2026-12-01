<?php

return [
    'enabled' => (bool) env('NH_YOOKASSA_ENABLED', false),
    'test_mode' => (bool) env('NH_YOOKASSA_TEST_MODE', true),
    'shop_id' => (string) env('NH_YOOKASSA_SHOP_ID', ''),
    'secret_key' => (string) env('NH_YOOKASSA_SECRET_KEY', ''),
    // Full URL of our balance page, not of the payment provider.
    'return_url' => env('NH_YOOKASSA_RETURN_URL', rtrim((string) env('APP_URL', ''), '/').'/balance'),
    // Explicit production gate: verify contract, fiscalization and refund procedure first.
    'live_ready' => (bool) env('NH_YOOKASSA_LIVE_READY', false),
    'receipt_mode' => env('NH_YOOKASSA_RECEIPT_MODE', 'none'), // none (test only), advance, external
    'vat_code' => env('NH_YOOKASSA_VAT_CODE'),
];
