<?php

namespace App\Support\Integrations;

/**
 * A Microsoft Teams channel through a Workflows webhook ("Post to a channel when a webhook
 * request is received"); the older Office 365 connector webhooks are taken too while they last.
 * The text goes as an Adaptive Card.
 */
class MicrosoftTeams extends WebhookChat
{
    public function key(): string
    {
        return 'microsoft_teams';
    }

    public function kind(): string
    {
        return 'chat';
    }

    public function label(): string
    {
        return 'Microsoft Teams';
    }

    public function description(): string
    {
        return 'Post notifications and messages to a Teams channel through a Workflows webhook.';
    }

    protected function placeholder(): string
    {
        return 'https://….logic.azure.com/workflows/…';
    }

    protected function help(): string
    {
        return 'In Teams: the channel’s ⋯ → Workflows → “Post to a channel when a webhook request is received”, then copy the URL it gives.';
    }

    protected function urlProblem(string $url): ?string
    {
        return self::onHosts($url, ['logic.azure.com', 'powerplatform.com', 'powerautomate.com', 'webhook.office.com'])
            ? null : __('Use the URL Teams Workflows gives (https://….logic.azure.com/… or ….powerplatform.com/…).');
    }

    protected function payload(string $text): array
    {
        return ['type' => 'message', 'attachments' => [[
            'contentType' => 'application/vnd.microsoft.card.adaptive',
            'content' => ['$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json', 'type' => 'AdaptiveCard', 'version' => '1.4',
                'body' => [['type' => 'TextBlock', 'text' => $text, 'wrap' => true]]],
        ]]];
    }

    protected function limit(): int
    {
        return 20000;
    }
}
