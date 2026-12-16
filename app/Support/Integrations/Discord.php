<?php

namespace App\Support\Integrations;

use Illuminate\Http\Client\Response;

/** A Discord channel webhook. */
class Discord extends WebhookChat
{
    public function key(): string
    {
        return 'discord';
    }

    public function kind(): string
    {
        return 'chat';
    }

    public function label(): string
    {
        return 'Discord';
    }

    public function description(): string
    {
        return 'Post notifications and messages to a Discord channel through a webhook.';
    }

    protected function placeholder(): string
    {
        return 'https://discord.com/api/webhooks/…';
    }

    protected function help(): string
    {
        return 'In Discord: channel settings → Integrations → Webhooks → New Webhook, then Copy Webhook URL.';
    }

    protected function urlProblem(string $url): ?string
    {
        return self::onHosts($url, ['discord.com', 'discordapp.com']) && str_contains($url, '/api/webhooks/')
            ? null : __('The webhook URL must start with https://discord.com/api/webhooks/.');
    }

    /** ?wait=true: Discord answers with the message, so its id is kept. */
    protected function postUrl(string $url): string
    {
        return $url.(str_contains($url, '?') ? '&' : '?').'wait=true';
    }

    protected function payload(string $text): array
    {
        // No @everyone or role pings from a notification's text.
        return ['content' => $text, 'allowed_mentions' => ['parse' => []]];
    }

    protected function limit(): int
    {
        return 2000;
    }

    protected function messageId(Response $response): ?string
    {
        $id = $response->json('id');

        return is_scalar($id) ? (string) $id : null;
    }
}
