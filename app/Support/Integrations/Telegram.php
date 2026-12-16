<?php

namespace App\Support\Integrations;

use App\Models\Integration;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** A Telegram bot posting to a chat, group or channel it was added to (Bot API sendMessage). */
class Telegram extends Provider implements ChatProvider
{
    public function key(): string
    {
        return 'telegram';
    }

    public function kind(): string
    {
        return 'chat';
    }

    public function label(): string
    {
        return 'Telegram';
    }

    public function description(): string
    {
        return 'Post notifications and messages to a Telegram chat, group or channel through your bot.';
    }

    public function fields(): array
    {
        return [
            ['key' => 'bot_token', 'label' => 'Bot token', 'type' => 'secret', 'required' => true, 'help' => 'From @BotFather: /newbot, then copy the token.'],
            ['key' => 'chat', 'label' => 'Chat', 'type' => 'text', 'required' => true, 'placeholder' => '-1001234567890 or @mychannel', 'help' => 'The chat id or @channel name. Add the bot to the group or channel first.'],
        ];
    }

    public function testTo(): ?array
    {
        return ['label' => 'Chat', 'placeholder' => 'Leave empty for the chat above'];
    }

    public function test(Integration $integration, ?string $to): string
    {
        $this->post($integration, $to, __('Test message from :app: your Telegram integration works.', ['app' => config('app.name')]));

        return __('Sent. Look for the message in the chat.');
    }

    public function post(Integration $integration, ?string $chat, string $text): ?string
    {
        $token = $integration->secret('bot_token');
        $chat = trim((string) ($chat ?: $integration->setting('chat')));
        throw_if($token === null || $chat === '', RuntimeException::class, __('Fill in the bot token and the chat.'));
        try {
            $response = Http::timeout(15)->asJson()->post("https://api.telegram.org/bot{$token}/sendMessage", [
                'chat_id' => $chat, 'text' => mb_substr($text, 0, 4096), 'disable_web_page_preview' => true,
            ]);
        } catch (ConnectionException) {
            // Its message holds the address, and so the token.
            throw new RuntimeException(__('Telegram could not be reached.'));
        }
        throw_unless($response->json('ok') === true, RuntimeException::class, 'Telegram: '.($response->json('description') ?? $response->status()));

        return (string) $response->json('result.message_id');
    }
}
