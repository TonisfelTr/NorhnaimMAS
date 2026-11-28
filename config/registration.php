<?php

return [
    'additional_sites_enabled' => env('REGISTRATION_ADDITIONAL_SITES_ENABLED', false),
    'membership_end_enabled' => env('REGISTRATION_MEMBERSHIP_END_ENABLED', false),
    'additional_clinics_enabled' => env('REGISTRATION_ADDITIONAL_CLINICS_ENABLED', false),
    'recaptcha_sitekey' => env('RECAPTCHAV3_SITEKEY'),
    'recaptcha_secret' =>
        env('REGISTRATION_RECAPTCHA_SECRET')
        ?: env('RECAPTCHAV3_SECRET')
        ?: env('RECAPTCHA_SECRET_KEY')
        ?: env('RECAPTCHA_SECRET'),

    'recaptcha_hostname' => env(
        'REGISTRATION_RECAPTCHA_HOSTNAME',
        ''
    ),

    'recaptcha_action' => env('REGISTRATION_RECAPTCHA_ACTION') ?: 'submit',
];
