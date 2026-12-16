<?php

return [
    'enabled' => env('STRIPE_CONNECT_ENABLED', false),
    'mode' => env('STRIPE_CONNECT_MODE', 'test'),
    'country' => env('STRIPE_CONNECT_COUNTRY', 'GB'),
    'secret' => env('STRIPE_CONNECT_WEBHOOK_SECRET'),
];
