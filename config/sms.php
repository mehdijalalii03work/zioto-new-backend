<?php

return [
    'default' => env('SMS_DRIVER', 'smsir'),

    'bale' => [
        'enabled' => env('BALE_ENABLED', false),
        'service_messages_enabled' => env('BALE_SERVICE_MESSAGES_ENABLED', true),
        'api_key' => env('BALE_API_KEY'),
        'bot_id' => env('BALE_BOT_ID'),
    ],

    'smsir' => [
        'api_key' => env('SMSIR_API_KEY'),
        'line_number' => env('SMSIR_LINE_NUMBER'),
        'template_id' => env('SMSIR_OTP_TEMPLATE_ID'),
        'username' => env('SMSIR_USERNAME'),
        'password' => env('SMSIR_PASSWORD'),
    ],
];
