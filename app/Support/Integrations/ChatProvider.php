<?php

namespace App\Support\Integrations;

use App\Models\Integration;

/** Posts text into a chat app (Telegram, Slack): the rows of chat_posts, and the tests. */
interface ChatProvider
{
    /** Posts $text to $chat (or the integration's own default chat); returns the service's id for it. */
    public function post(Integration $integration, ?string $chat, string $text): ?string;
}
