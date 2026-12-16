<?php

namespace App\Support\Integrations;

use App\Models\Integration;
use App\Support\CustomerSchema;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * A Viber bot of the company (its own, from Viber's commercial bot programme): messages people
 * send it arrive at our webhook and become messenger conversations; replies go back through the
 * bot. Viber signs each call with the bot's token. Check points the bot at our webhook.
 * Viber charges for messages the bot starts outside a 24-hour session after the person wrote;
 * people who unsubscribed can't be written to at all.
 */
class Viber extends Provider implements InboxProvider
{
    private const API = 'https://chatapi.viber.com/pa';

    public function key(): string
    {
        return 'viber';
    }

    public function kind(): string
    {
        return 'inbox';
    }

    public function label(): string
    {
        return 'Viber';
    }

    public function description(): string
    {
        return 'Messages to your Viber bot arrive in the messenger; your team answers there.';
    }

    public function fields(): array
    {
        return [
            ['key' => 'auth_token', 'label' => 'Bot token', 'type' => 'secret', 'required' => true, 'help' => 'The token Viber gave for your bot (Viber Admin Panel → your bot).'],
            ['key' => 'bot_name', 'label' => 'Bot name', 'type' => 'text', 'required' => true, 'help' => 'Shown as the sender of your replies, up to 28 characters.'],
            ['key' => 'role_id', 'label' => 'Answered by', 'type' => 'role', 'required' => true, 'help' => 'Everyone with this role sees and answers these conversations.'],
            ['key' => 'webhook_url', 'label' => 'Webhook URL', 'type' => 'readonly', 'help' => 'Filled in when saved. Check sets it on your bot for you.'],
            ['key' => 'verify_token', 'label' => 'Webhook key', 'type' => 'readonly'],
        ];
    }

    public function check(array $settings, array $secrets): array
    {
        $errors = [];
        $settings['bot_name'] = trim((string) ($settings['bot_name'] ?? ''));
        if (mb_strlen($settings['bot_name']) > 28) {
            $errors['settings.bot_name'] = __('Viber takes a sender name of at most 28 characters.');
        }
        if (! DB::table('roles')->where('id', (int) ($settings['role_id'] ?? 0))->exists()) {
            $errors['settings.role_id'] = __('Pick the role that answers.');
        }
        $token = (string) ($settings['verify_token'] ?? '');
        if (! preg_match('/^[A-Za-z0-9]{40}$/', $token)) {
            $token = Str::random(40);
        }
        $customer = CustomerSchema::current()?->code ?? (string) config('customers.first_code');

        return [[...$settings, 'verify_token' => $token, 'webhook_url' => url('/api/social/webhook/'.rawurlencode($customer).'/'.$token)], $errors];
    }

    /** Signs in, then points the bot's webhook here (Viber calls it once to check it). */
    public function test(Integration $integration, ?string $to): string
    {
        $account = $this->call($integration, 'get_account_info');
        $url = (string) $integration->setting('webhook_url');
        throw_unless(str_starts_with($url, 'https://'), RuntimeException::class, __('Viber needs an https address for the webhook; this server answers on :url.', ['url' => $url]));
        $this->call($integration, 'set_webhook', ['url' => $url, 'event_types' => ['message', 'subscribed', 'unsubscribed', 'conversation_started'], 'send_name' => true, 'send_photo' => true]);

        return __('Connected to the bot :name, and its webhook now points here.', ['name' => $account['name'] ?? '']);
    }

    public function verified(Integration $integration, Request $request): bool
    {
        $token = (string) $integration->secret('auth_token');
        $signature = $request->header('X-Viber-Content-Signature');

        return $token !== '' && is_string($signature) && hash_equals(hash_hmac('sha256', $request->getContent(), $token), $signature);
    }

    public function events(Integration $integration, array $payload): array
    {
        if (($payload['event'] ?? null) !== 'message' || ! is_array($payload['message'] ?? null)) {
            return [];
        }
        $sender = (array) ($payload['sender'] ?? []);
        $message = $payload['message'];
        $type = (string) ($message['type'] ?? 'text');
        $media = is_string($message['media'] ?? null) && str_starts_with($message['media'], 'https://') ? $message['media'] : null;

        return [[
            'platform' => 'viber', 'person' => (string) ($sender['id'] ?? ''),
            'name' => isset($sender['name']) ? mb_substr((string) $sender['name'], 0, 255) : null,
            'picture' => is_string($sender['avatar'] ?? null) && str_starts_with($sender['avatar'], 'https://') ? $sender['avatar'] : null,
            'username' => null, 'mid' => 'viber:'.($payload['message_token'] ?? ''),
            'text' => trim((string) ($message['text'] ?? '')),
            'attachments' => $type === 'text' ? [] : [['type' => $type === 'picture' ? 'image' : $type, 'url' => $media]],
            'echo' => false,
            'at' => isset($payload['timestamp']) ? Carbon::createFromTimestampMs((int) $payload['timestamp']) : now(),
        ]];
    }

    public function send(Integration $integration, string $recipient, string $text, bool $tagged): ?string
    {
        $answer = $this->call($integration, 'send_message', [
            'receiver' => $recipient, 'min_api_version' => 1, 'type' => 'text', 'text' => $text,
            'sender' => ['name' => mb_substr((string) $integration->setting('bot_name') ?: config('app.name'), 0, 28)],
        ]);

        return isset($answer['message_token']) ? 'viber:'.$answer['message_token'] : null;
    }

    /** A subscribed person can always be written to; until shows the free 24-hour session. */
    public function window(Integration $integration, object $contact): array
    {
        $until = $contact->last_incoming_at ? Carbon::parse($contact->last_incoming_at)->addHours(24) : null;

        return [true, false, $until?->isFuture() ? $until->toIso8601String() : null];
    }

    public function partLength(string $platform): int
    {
        return 7000;
    }

    /** @return array<string, mixed> */
    private function call(Integration $integration, string $method, array $body = []): array
    {
        try {
            $response = Http::timeout(20)->acceptJson()->asJson()->withHeaders(['X-Viber-Auth-Token' => (string) $integration->secret('auth_token')])
                ->post(self::API.'/'.$method, (object) $body);
        } catch (ConnectionException) {
            throw new RuntimeException(__('Viber could not be reached.'));
        }
        $answer = $response->json() ?? [];
        $status = $answer['status'] ?? null;
        if ($response->failed() || $status !== 0) {
            throw new RuntimeException($status === 6
                ? __('This person has unsubscribed from your Viber bot, so Viber delivers nothing to them.')
                : __('Viber: :message', ['message' => Str::limit((string) ($answer['status_message'] ?? $response->status()), 300)]));
        }

        return $answer;
    }
}
