<?php

namespace App\Support\Integrations;

/**
 * A Mattermost incoming webhook, on the company's own Mattermost server (which may be inside its
 * network: admins set it, as other company connections).
 */
class Mattermost extends WebhookChat
{
    public function key(): string
    {
        return 'mattermost';
    }

    public function kind(): string
    {
        return 'chat';
    }

    public function label(): string
    {
        return 'Mattermost';
    }

    public function description(): string
    {
        return 'Post notifications and messages to a Mattermost channel through an incoming webhook.';
    }

    protected function placeholder(): string
    {
        return 'https://chat.example.com/hooks/…';
    }

    protected function help(): string
    {
        return 'In Mattermost: Integrations → Incoming Webhooks → Add, pick the channel, then copy the URL.';
    }

    protected function urlProblem(string $url): ?string
    {
        if ($problem = OpenAiCompatible::urlProblem($url, allowPrivate: true)) {
            return $problem;
        }

        return str_contains((string) parse_url($url, PHP_URL_PATH), '/hooks/') ? null : __('Use the incoming webhook URL Mattermost gives (…/hooks/…).');
    }

    protected function payload(string $text): array
    {
        return ['text' => $text];
    }

    protected function limit(): int
    {
        return 16000;
    }
}
