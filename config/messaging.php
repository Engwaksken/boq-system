<?php

/*
| Text messages (SMS and WhatsApp) for the morning brief and other short alerts.
| Leave the driver as "log" until an account is set up: messages are then only
| written to the application log, so nothing is sent by accident.
*/

return [
    // log | africastalking (SMS) | whatsapp (Meta WhatsApp Cloud API)
    'sms_driver' => env('SMS_DRIVER', 'log'),
    'whatsapp_driver' => env('WHATSAPP_DRIVER', 'log'),

    // Country code added to local numbers such as 0772 123456 (no "+").
    'default_country_code' => env('SMS_DEFAULT_COUNTRY_CODE', '256'),

    'africastalking' => [
        'username' => env('AFRICASTALKING_USERNAME'),
        'api_key' => env('AFRICASTALKING_API_KEY'),
        'from' => env('AFRICASTALKING_FROM'),
        // The sandbox username is "sandbox"; its endpoint differs from live.
        'endpoint' => env('AFRICASTALKING_ENDPOINT', 'https://api.africastalking.com/version1/messaging'),
    ],

    'whatsapp' => [
        'token' => env('WHATSAPP_TOKEN'),
        'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),
        'api_version' => env('WHATSAPP_API_VERSION', 'v21.0'),
        // Business-initiated WhatsApp messages must use an approved template.
        // The morning brief template takes two body parameters: {{1}} name, {{2}} summary + link.
        'morning_brief_template' => env('WHATSAPP_MORNING_BRIEF_TEMPLATE', 'morning_brief'),
        'template_language' => env('WHATSAPP_TEMPLATE_LANGUAGE', 'en'),
    ],

    // Morning brief: sent at this local time (Admin > Settings timezone) on these days (1 = Monday).
    'morning_brief_time' => env('MORNING_BRIEF_TIME', '07:00'),
    'morning_brief_days' => array_map('intval', explode(',', (string) env('MORNING_BRIEF_DAYS', '1,2,3,4,5,6'))),
];
