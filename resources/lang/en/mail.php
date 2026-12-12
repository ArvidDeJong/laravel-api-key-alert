<?php

return [

    'failed' => [
        'heading' => 'The :service API key no longer works',
        'heading_with_key' => 'The :service API key :key no longer works',
        'intro' => ':service rejected the API key of :app. The provider gave this reason:',
        'next_steps' => 'Check the key and its restrictions (allowed IP addresses, referrers and enabled APIs) and the billing of the account. The reason above often names the IP address the request came from.',
        'next_steps_heading' => 'What to check',
        'subject' => '[:app] The :service API key no longer works',
        'subject_with_key' => '[:app] The :service API key :key no longer works',
        'throttle' => 'You get at most one mail per hour about this service, and a mail once the key works again.|You get at most one mail per :hours hours about this service, and a mail once the key works again.',
    ],

    'environment' => [
        'failed' => [
            'heading' => 'The environment settings of :app are wrong',
            'intro' => ':app runs with settings that should not be active on this server:',
            'next_steps' => 'Open the .env file on the server, correct the values and run "php artisan config:clear" (or "config:cache" if the config is cached).',
            'next_steps_heading' => 'What to do',
            'reminder' => 'You get this mail again after every daily check that still finds a wrong setting, and once more when everything is right.',
            'setting' => 'is :actual, expected :expected',
            'subject' => '[:app] The environment settings are wrong',
        ],
        'recovered' => [
            'heading' => 'The environment settings of :app are right again',
            'intro' => 'Every setting the environment check watches has its expected value again.',
            'since' => 'They were wrong from :since.',
            'subject' => '[:app] The environment settings are right again',
        ],
    ],

    'fields' => [
        'app' => 'Application',
        'app_url' => 'URL',
        'environment' => 'Environment',
        'exception' => 'Exception',
        'key' => 'Key',
        'server' => 'Server',
        'source' => 'Found by',
        'status' => 'HTTP status',
        'time' => 'Time',
        'url' => 'Request',
    ],

    'missing_keys' => [
        'failed' => [
            'heading' => 'API keys of :app are missing',
            'intro' => ':app runs on this server without a value for these keys:',
            'next_steps' => 'Add the keys to the .env file on the server and run "php artisan config:clear" (or "config:cache" if the config is cached).',
            'next_steps_heading' => 'What to do',
            'reminder' => 'You get this mail again after every daily check that still finds a missing key, and once more when every key is set.',
            'subject' => '[:app] API keys are missing',
        ],
        'recovered' => [
            'heading' => 'Every API key of :app is set again',
            'intro' => 'Every key the required keys check watches has a value again.',
            'since' => 'Keys were missing from :since.',
            'subject' => '[:app] Every API key is set again',
        ],
    ],

    'recovered' => [
        'heading' => 'The :service API key works again',
        'heading_with_key' => 'The :service API key :key works again',
        'intro' => ':service accepts the API key of :app again.',
        'since' => 'It was rejected from :since.',
        'subject' => '[:app] The :service API key works again',
        'subject_with_key' => '[:app] The :service API key :key works again',
    ],

];
