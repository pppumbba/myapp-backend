<?php

namespace App\Support\Integrations;

use Illuminate\Http\Client\Response;

/** A Google Chat space's incoming webhook. */
class GoogleChat extends WebhookChat
{
    public function key(): string
    {
        return 'google_chat';
    }

    public function kind(): string
    {
        return 'chat';
    }

    public function label(): string
    {
        return 'Google Chat';
    }

    public function description(): string
    {
        return 'Post notifications and messages to a Google Chat space through a webhook.';
    }

    protected function placeholder(): string
    {
        return 'https://chat.googleapis.com/v1/spaces/…/messages?key=…&token=…';
    }

    protected function help(): string
    {
        return 'In Google Chat: the space’s name → Apps & integrations → Webhooks → Add webhook, then copy the URL.';
    }

    protected function urlProblem(string $url): ?string
    {
        return self::onHosts($url, ['chat.googleapis.com']) && str_contains($url, '/v1/spaces/')
            ? null : __('The webhook URL must start with https://chat.googleapis.com/v1/spaces/.');
    }

    protected function payload(string $text): array
    {
        return ['text' => $text];
    }

    protected function limit(): int
    {
        return 4000;
    }

    protected function messageId(Response $response): ?string
    {
        $name = $response->json('name');

        return is_string($name) ? $name : null;
    }
}
