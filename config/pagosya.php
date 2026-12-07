<?php

return [
    'environment' => env('PAGOSYA_ENVIRONMENT', 'sandbox'),
    'api_key' => env('PAGOSYA_API_KEY'),
    'webhook_secret' => env('PAGOSYA_WEBHOOK_SECRET'),
    'billing_token' => env('PAGOSYA_BILLING_TOKEN'),
    'base_url' => 'https://nbjwpakpimrqfocsxkda.supabase.co/functions/v1',
    'success_url' => env('PAGOSYA_SUCCESS_URL'),
    'cancel_url' => env('PAGOSYA_CANCEL_URL'),
    'expiration_minutes' => 5,
    'branding_mode' => null,
    'timeout' => 15,
];
