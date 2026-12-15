<?php

/*
 * The integration API (/api/v1): API keys other apps use to read and change records, and the
 * webhooks they subscribe to (App\Support\ApiClients, App\Support\Webhooks).
 */
return [

    /** Requests one API key may make per minute. */
    'rate_limit' => (int) env('API_RATE_LIMIT', 120),

    /** Records one list request returns at most. */
    'max_per_page' => 100,

    'webhooks' => [
        /** Webhooks one API key may have. */
        'max_per_client' => 20,

        /** Seconds a delivery waits for the receiving app to answer. */
        'timeout' => 10,

        /** Tries per delivery, and the seconds between them. */
        'tries' => 5,
        'backoff' => [10, 60, 300, 1800],

        /** A webhook whose deliveries fail this many times in a row is switched off. */
        'disable_after' => 20,

        /**
         * Addresses on private or local networks are refused, so a key can't make the server call
         * itself or its neighbours. Only a local machine may turn this off (APP_ENV=local).
         */
        'allow_private_hosts' => env('APP_ENV') === 'local' && (bool) env('API_WEBHOOKS_ALLOW_PRIVATE', false),
    ],
];
