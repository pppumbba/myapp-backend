<?php

namespace App\Support\Integrations;

use App\Models\Integration;
use App\Support\CustomerSchema;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * A Facebook Page (and the Instagram professional account linked to it) through the company's
 * own Meta app: people's messages arrive at our webhook and become messenger conversations;
 * replies go back through Meta's Send API with the Page's token (App\Support\SocialInbox).
 * Meta signs every webhook call with the app secret; the verify token only proves the address.
 */
class MetaMessaging extends Provider implements InboxProvider
{
    public const GRAPH = 'https://graph.facebook.com/v23.0';

    public function key(): string
    {
        return 'meta_messaging';
    }

    public function kind(): string
    {
        return 'inbox';
    }

    public function label(): string
    {
        return 'Facebook & Instagram';
    }

    public function description(): string
    {
        return 'Messages to your Facebook Page and Instagram account arrive in the messenger; your team answers there.';
    }

    public function fields(): array
    {
        return [
            ['key' => 'page_id', 'label' => 'Facebook Page ID', 'type' => 'text', 'required' => true, 'help' => 'Page → About → Page transparency, or the Page’s settings in Meta Business Suite.'],
            ['key' => 'instagram_id', 'label' => 'Instagram account ID', 'type' => 'text', 'help' => 'The Instagram professional account linked to the Page. Leave empty for Facebook only.'],
            ['key' => 'page_token', 'label' => 'Page access token', 'type' => 'secret', 'required' => true, 'help' => 'A long-lived Page token of your Meta app with pages_messaging (and instagram_manage_messages for Instagram).'],
            ['key' => 'app_secret', 'label' => 'App secret', 'type' => 'secret', 'required' => true, 'help' => 'Meta app → App settings → Basic. Used to check that messages really come from Meta.'],
            ['key' => 'role_id', 'label' => 'Answered by', 'type' => 'role', 'required' => true, 'help' => 'Everyone with this role sees and answers these conversations.'],
            ['key' => 'human_agent', 'label' => 'Human agent replies', 'type' => 'select', 'options' => ['no', 'yes'], 'default' => 'no', 'help' => 'Yes only after Meta approved the Human Agent feature for your app: people may then answer up to 7 days after a message, not 24 hours.'],
            ['key' => 'webhook_url', 'label' => 'Callback URL', 'type' => 'readonly', 'help' => 'Filled in when saved. In your Meta app: Webhooks → Page (and Instagram) → this Callback URL and the Verify token below; subscribe to messages and message_echoes.'],
            ['key' => 'verify_token', 'label' => 'Verify token', 'type' => 'readonly'],
        ];
    }

    public function check(array $settings, array $secrets): array
    {
        $errors = [];
        foreach (['page_id', 'instagram_id'] as $key) {
            $settings[$key] = isset($settings[$key]) ? trim((string) $settings[$key]) : null;
            if ($settings[$key] && ! ctype_digit($settings[$key])) {
                $errors["settings.{$key}"] = __('An ID has only digits.');
            }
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

    public function test(Integration $integration, ?string $to): string
    {
        $page = $this->graph($integration, 'GET', '/me', ['fields' => 'id,name']);
        throw_unless((string) ($page['id'] ?? '') === (string) $integration->setting('page_id'), RuntimeException::class, __('The token belongs to another Page (:name).', ['name' => $page['name'] ?? '?']));
        if ($ig = $integration->setting('instagram_id')) {
            $linked = $this->graph($integration, 'GET', '/'.$integration->setting('page_id'), ['fields' => 'instagram_business_account'])['instagram_business_account']['id'] ?? null;
            throw_unless((string) $linked === (string) $ig, RuntimeException::class, __('Instagram account :id is not the one linked to this Page.', ['id' => $ig]));
        }

        return __('Connected to :name. Messages will arrive once the webhook is set up in your Meta app.', ['name' => $page['name'] ?? '']);
    }

    /**
     * Sends a text to a person (POST /me/messages). Inside the 24 hours: a response; later, only
     * with the Human Agent tag.
     *
     * @return string|null Meta's message id
     */
    public function send(Integration $integration, string $recipient, string $text, bool $tagged): ?string
    {
        $body = ['recipient' => ['id' => $recipient], 'message' => ['text' => $text]];
        $body += $tagged ? ['messaging_type' => 'MESSAGE_TAG', 'tag' => 'HUMAN_AGENT'] : ['messaging_type' => 'RESPONSE'];

        return $this->graph($integration, 'POST', '/me/messages', $body)['message_id'] ?? null;
    }

    /**
     * A person's name and picture, as far as Meta tells (none when it won't).
     *
     * @return array{name: ?string, username: ?string, picture: ?string}
     */
    public function profile(Integration $integration, string $platform, string $id): array
    {
        try {
            $p = $platform === 'instagram'
                ? $this->graph($integration, 'GET', '/'.$id, ['fields' => 'name,username,profile_pic'])
                : $this->graph($integration, 'GET', '/'.$id, ['fields' => 'first_name,last_name,profile_pic']);
        } catch (RuntimeException) {
            return ['name' => null, 'username' => null, 'picture' => null];
        }
        $name = trim(($p['name'] ?? '') ?: trim(($p['first_name'] ?? '').' '.($p['last_name'] ?? '')));

        return ['name' => $name ?: ($p['username'] ?? null), 'username' => $p['username'] ?? null, 'picture' => is_string($p['profile_pic'] ?? null) && str_starts_with($p['profile_pic'], 'https://') ? $p['profile_pic'] : null];
    }

    /** Whether a webhook call's body was signed with the app's secret (X-Hub-Signature-256). */
    public function verified(Integration $integration, Request $request): bool
    {
        $secret = (string) $integration->secret('app_secret');
        $signature = $request->header('X-Hub-Signature-256');

        return $secret !== '' && is_string($signature) && hash_equals('sha256='.hash_hmac('sha256', $request->getContent(), $secret), $signature);
    }

    /** Messages in a call for the Page (object page) or its Instagram account (object instagram); echoes are the Page's own. */
    public function events(Integration $integration, array $payload): array
    {
        $platform = ($payload['object'] ?? '') === 'instagram' ? 'instagram' : 'facebook';
        $own = array_filter([(string) $integration->setting('page_id'), (string) $integration->setting('instagram_id')]);
        $events = [];
        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            foreach ((array) ($entry['messaging'] ?? []) as $event) {
                $message = $event['message'] ?? null;
                if (! is_array($message) || ! empty($message['is_deleted']) || empty($message['mid'])) {
                    continue;
                }
                $echo = ! empty($message['is_echo']);
                $person = (string) ($echo ? ($event['recipient']['id'] ?? '') : ($event['sender']['id'] ?? ''));
                if ($person === '' || in_array($person, $own, true)) {
                    continue;
                }
                $events[] = [
                    'platform' => $platform, 'person' => $person, 'name' => null, 'picture' => null, 'username' => null,
                    'mid' => (string) $message['mid'], 'text' => trim((string) ($message['text'] ?? '')),
                    'attachments' => collect((array) ($message['attachments'] ?? []))
                        ->map(fn ($a) => ['type' => (string) ($a['type'] ?? 'file'), 'url' => is_string($a['payload']['url'] ?? null) && str_starts_with($a['payload']['url'], 'https://') ? $a['payload']['url'] : null])
                        ->values()->all(),
                    'echo' => $echo,
                    'at' => isset($event['timestamp']) ? Carbon::createFromTimestampMs((int) $event['timestamp']) : now(),
                ];
            }
        }

        return $events;
    }

    /** 24 hours after the person's last message; with Human Agent replies switched on, 7 days, tagged. */
    public function window(Integration $integration, object $contact): array
    {
        $last = $contact->last_incoming_at ? Carbon::parse($contact->last_incoming_at) : null;
        if (! $last) {
            return [false, false, null];
        }
        if ($last->gt(now()->subHours(24))) {
            $until = $integration->setting('human_agent') === 'yes' ? $last->copy()->addDays(7) : $last->copy()->addHours(24);

            return [true, false, $until->toIso8601String()];
        }
        $human = $integration->setting('human_agent') === 'yes' && $last->gt(now()->subDays(7));

        return [$human, $human, $human ? $last->copy()->addDays(7)->toIso8601String() : null];
    }

    public function partLength(string $platform): int
    {
        return $platform === 'instagram' ? 1000 : 2000;
    }

    /** @return array<string, mixed> */
    private function graph(Integration $integration, string $method, string $path, array $data = []): array
    {
        $http = Http::timeout(20)->acceptJson()->withToken((string) $integration->secret('page_token'));
        try {
            /** @var Response $response */
            $response = $method === 'GET' ? $http->get(self::GRAPH.$path, $data) : $http->asJson()->post(self::GRAPH.$path, $data);
        } catch (ConnectionException) {
            throw new RuntimeException(__('Meta could not be reached.'));
        }
        if ($response->failed()) {
            throw new RuntimeException(__('Meta: :message', ['message' => Str::limit((string) ($response->json('error.message') ?? $response->status()), 300)]));
        }

        return $response->json() ?? [];
    }
}
