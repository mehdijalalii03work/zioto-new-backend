<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'shahkar' => [
        'api_key' => env('SHAHKAR_API_KEY'),
        'secret_key' => env('SHAHKAR_SECRET_KEY'),
        'base_url' => env('SHAHKAR_BASE_URL', 'https://napi.jibit.ir/ide'),
    ],

    'jibit_ppg' => [
        'api_key' => env('JIBIT_PPG_API_KEY'),
        'secret_key' => env('JIBIT_PPG_SECRET_KEY'),
    ],

    'parspack_gmail' => [
        'client_id' => env('PARSPACK_GMAIL_CLIENT_ID'),
        'client_secret' => env('PARSPACK_GMAIL_CLIENT_SECRET'),
        'sender' => env('PARSPACK_INVOICE_EMAIL_SENDER'),
        'pubsub_topic' => env('PARSPACK_GMAIL_PUBSUB_TOPIC'),
        'pubsub_audience' => env('PARSPACK_GMAIL_PUBSUB_AUDIENCE'),
        'pubsub_service_account' => env('PARSPACK_GMAIL_PUBSUB_SERVICE_ACCOUNT'),
    ],

    'tokeniko' => [
        'silver_price_secret' => env('TOKENIKO_SILVER_PRICE_SECRET', ''),
    ],

    'blog_revalidation' => [
        'url' => env('BLOG_REVALIDATION_URL', 'https://sawiss.com/api/revalidate'),
        'secret' => env('BLOG_REVALIDATION_SECRET'),
    ],

    'pelle_gold' => [
        'api_token' => env('PELLE_GOLD_API_TOKEN'),
    ],

    'digiexpress' => [
        'base_url' => env('DIGIEXPRESS_BASE_URL', 'https://api-demo.digiexpress.ir'),
        'username' => env('DIGIEXPRESS_USERNAME'),
        'password' => env('DIGIEXPRESS_PASSWORD'),
        'webhook_token' => env('DIGIEXPRESS_WEBHOOK_TOKEN'),
        'origin_city_id' => env('DIGIEXPRESS_ORIGIN_CITY_ID'),
        'origin_point_id' => env('DIGIEXPRESS_ORIGIN_POINT_ID'),
        'origin_address' => env('DIGIEXPRESS_ORIGIN_ADDRESS'),
        'origin_building_number' => env('DIGIEXPRESS_ORIGIN_BUILDING_NUMBER'),
        'origin_postal_code' => env('DIGIEXPRESS_ORIGIN_POSTAL_CODE'),
        'origin_latitude' => env('DIGIEXPRESS_ORIGIN_LATITUDE'),
        'origin_longitude' => env('DIGIEXPRESS_ORIGIN_LONGITUDE'),
        'sender_first_name' => env('DIGIEXPRESS_SENDER_FIRST_NAME'),
        'sender_last_name' => env('DIGIEXPRESS_SENDER_LAST_NAME'),
        'sender_national_code' => env('DIGIEXPRESS_SENDER_NATIONAL_CODE'),
        'sender_mobile' => env('DIGIEXPRESS_SENDER_MOBILE'),
        'sender_phone' => env('DIGIEXPRESS_SENDER_PHONE'),
        'parcel_weight_grams' => env('DIGIEXPRESS_PARCEL_WEIGHT_GRAMS'),
        'parcel_length_cm' => env('DIGIEXPRESS_PARCEL_LENGTH_CM'),
        'parcel_width_cm' => env('DIGIEXPRESS_PARCEL_WIDTH_CM'),
        'parcel_height_cm' => env('DIGIEXPRESS_PARCEL_HEIGHT_CM'),
        'parcel_packaging_type' => env('DIGIEXPRESS_PARCEL_PACKAGING_TYPE', 'box'),
        'parcel_characteristic' => env('DIGIEXPRESS_PARCEL_CHARACTERISTIC', 'normal'),
        'estimated_weight_grams' => env('DIGIEXPRESS_ESTIMATED_WEIGHT_GRAMS'),
        'estimated_length_cm' => env('DIGIEXPRESS_ESTIMATED_LENGTH_CM'),
        'estimated_width_cm' => env('DIGIEXPRESS_ESTIMATED_WIDTH_CM'),
        'estimated_height_cm' => env('DIGIEXPRESS_ESTIMATED_HEIGHT_CM'),
    ],

];
