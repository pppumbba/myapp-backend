<?php

/*
 * Text messages (App\Support\Sms). Anything that inserts a row into sms_messages with
 * status "queued" (a stage query, a form, a process flow) gets it sent by `sms:send`,
 * which the scheduler runs every minute in every customer schema.
 *
 * SMS_DRIVER:
 *  - log:    writes each message to the Laravel log and marks it sent (the default; for development).
 *  - twilio: Twilio's Messages API (SMS_TWILIO_SID, SMS_TWILIO_TOKEN, SMS_FROM).
 *  - http:   any gateway with an HTTP API. SMS_HTTP_URL may hold {to}, {text} and {from} (URL-encoded);
 *            SMS_HTTP_BODY is an optional JSON body with the same placeholders (JSON-escaped), sent with
 *            SMS_HTTP_METHOD (GET or POST); SMS_HTTP_HEADERS a JSON object of headers; SMS_HTTP_ID_PATH a
 *            dot path into the JSON reply for the gateway's message id. Any 2xx reply counts as sent.
 */
return [
    'driver' => env('SMS_DRIVER', 'log'),

    'from' => env('SMS_FROM'),

    /** Tries before a message is marked failed. */
    'tries' => (int) env('SMS_TRIES', 3),

    /** Messages sent per run, per customer. */
    'batch' => (int) env('SMS_BATCH', 100),

    'twilio' => [
        'sid' => env('SMS_TWILIO_SID'),
        'token' => env('SMS_TWILIO_TOKEN'),
    ],

    'http' => [
        'url' => env('SMS_HTTP_URL'),
        'method' => env('SMS_HTTP_METHOD', 'POST'),
        'body' => env('SMS_HTTP_BODY'),
        'headers' => env('SMS_HTTP_HEADERS'),
        'id_path' => env('SMS_HTTP_ID_PATH'),
    ],
];
