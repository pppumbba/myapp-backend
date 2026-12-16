<?php

namespace App\Support\Integrations;

use App\Models\Integration;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/** A Slack incoming webhook: posts to the one channel it was made for. */
class Slack extends Provider implements ChatProvider
{
    public function key(): string
    {
        return 'slack';
    }

    public function kind(): string
    {
        return 'chat';
    }

    public function label(): string
    {
        return 'Slack';
    }

    public function description(): string
    {
        return 'Post notifications and messages to a Slack channel through an incoming webhook.';
    }

    public function fields(): array
    {
        return [
            ['key' => 'webhook_url', 'label' => 'Webhook URL', 'type' => 'secret', 'required' => true, 'placeholder' => 'https://hooks.slack.com/services/…', 'help' => 'In Slack: Apps → Incoming WebHooks → Add to a channel, then copy the Webhook URL.'],
        ];
    }

    public function test(Integration $integration, ?string $to): string
    {
        $this->post($integration, null, __('Test message from :app: your Slack integration works.', ['app' => config('app.name')]));

        return __('Sent. Look for the message in the channel.');
    }

    /** The webhook always posts to its own channel, so $chat is not used. */
    public function post(Integration $integration, ?string $chat, string $text): ?string
    {
        $url = (string) $integration->secret('webhook_url');
        throw_unless(Str::startsWith($url, 'https://hooks.slack.com/'), RuntimeException::class, __('The webhook URL must start with https://hooks.slack.com/.'));
        try {
            $response = Http::timeout(15)->asJson()->post($url, ['text' => mb_substr($text, 0, 40000)]);
        } catch (ConnectionException) {
            throw new RuntimeException(__('Slack could not be reached.'));
        }
        throw_unless($response->successful(), RuntimeException::class, 'Slack: '.Str::limit($response->body() ?: (string) $response->status(), 200));

        return null;
    }
}
