<?php

return [
    'gateway_url' => env('PAYMENTS_GATEWAY_URL'),
    'gateway_token' => env('PAYMENTS_GATEWAY_TOKEN'),
    'custody_url' => env('PAYMENTS_CUSTODY_URL'),
    'custody_token' => env('PAYMENTS_CUSTODY_TOKEN'),
    'webhook_secret' => env('PAYMENTS_WEBHOOK_SECRET'),
];
