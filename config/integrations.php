<?php

/*
 * A company's integrations with outside services (App\Support\Integrations). Their keys are kept
 * per company in the integrations table, not here; these are the limits that apply to all.
 */
return [

    /** Tries before a chat post (chat_posts) is marked failed. */
    'chat_tries' => (int) env('INTEGRATIONS_CHAT_TRIES', 3),

    /** Chat posts sent per run, per company. */
    'chat_batch' => (int) env('INTEGRATIONS_CHAT_BATCH', 100),
];
