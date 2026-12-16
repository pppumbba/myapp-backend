<?php

namespace App\Support\Integrations;

use App\Models\Integration;
use App\Support\CustomerSchema;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * A WhatsApp Business number through Meta's Cloud API, with the company's own Meta app:
 * messages to the number arrive at our webhook and become messenger conversations; replies go
 * back from the number. WhatsApp allows free-form replies for 24 hours after the person's last
 * message; after that only templates approved in WhatsApp Manager, read from Meta when needed
 * (templates) and sent with their variables filled in (sendTemplate).
 */
class WhatsApp extends Provider implements InboxProvider
{
    public function key(): string
    {
        return 'whatsapp';
    }

    public function kind(): string
    {
        return 'inbox';
    }

    public function label(): string
    {
        return 'WhatsApp';
    }

    public function description(): string
    {
        return 'Messages to your WhatsApp Business number arrive in the messenger; your team answers there.';
    }

    public function fields(): array
    {
        return [
            ['key' => 'phone_number_id', 'label' => 'Phone number ID', 'type' => 'text', 'required' => true, 'help' => 'Meta app → WhatsApp → API setup: the ID of your business number (not the number itself).'],
            ['key' => 'access_token', 'label' => 'Access token', 'type' => 'secret', 'required' => true, 'help' => 'A permanent token of a system user with whatsapp_business_messaging (Business settings → System users).'],
            ['key' => 'app_secret', 'label' => 'App secret', 'type' => 'secret', 'required' => true, 'help' => 'Meta app → App settings → Basic. Used to check that messages really come from Meta.'],
            ['key' => 'waba_id', 'label' => 'WhatsApp Business Account ID', 'type' => 'text', 'help' => 'Needed for templates: Meta app → WhatsApp → API setup, or Business settings → WhatsApp accounts.'],
            ['key' => 'country_code', 'label' => 'Country code', 'type' => 'text', 'default' => '976', 'help' => 'Put before numbers saved without one (e.g. 99112233), for templates sent by notifications.'],
            ['key' => 'role_id', 'label' => 'Answered by', 'type' => 'role', 'required' => true, 'help' => 'Everyone with this role sees and answers these conversations.'],
            ['key' => 'webhook_url', 'label' => 'Callback URL', 'type' => 'readonly', 'help' => 'Filled in when saved. In your Meta app: WhatsApp → Configuration → Webhook: this Callback URL and the Verify token below; subscribe to messages.'],
            ['key' => 'verify_token', 'label' => 'Verify token', 'type' => 'readonly'],
        ];
    }

    public function check(array $settings, array $secrets): array
    {
        $errors = [];
        $settings['phone_number_id'] = trim((string) ($settings['phone_number_id'] ?? ''));
        if (! ctype_digit($settings['phone_number_id'])) {
            $errors['settings.phone_number_id'] = __('An ID has only digits.');
        }
        if (! DB::table('roles')->where('id', (int) ($settings['role_id'] ?? 0))->exists()) {
            $errors['settings.role_id'] = __('Pick the role that answers.');
        }
        $settings['waba_id'] = trim((string) ($settings['waba_id'] ?? '')) ?: null;
        if ($settings['waba_id'] && ! ctype_digit($settings['waba_id'])) {
            $errors['settings.waba_id'] = __('An ID has only digits.');
        }
        $settings['country_code'] = ltrim(trim((string) ($settings['country_code'] ?? '')), '+') ?: null;
        if ($settings['country_code'] && ! preg_match('/^\d{1,4}$/', $settings['country_code'])) {
            $errors['settings.country_code'] = __('A country code has 1 to 4 digits, like 976.');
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
        $number = $this->graph($integration, 'GET', '/'.$integration->setting('phone_number_id'), ['fields' => 'display_phone_number,verified_name']);

        return __('Connected to :name (:number). Messages will arrive once the webhook is set up in your Meta app.', ['name' => $number['verified_name'] ?? '', 'number' => $number['display_phone_number'] ?? '']);
    }

    public function verified(Integration $integration, Request $request): bool
    {
        $secret = (string) $integration->secret('app_secret');
        $signature = $request->header('X-Hub-Signature-256');

        return $secret !== '' && is_string($signature) && hash_equals('sha256='.hash_hmac('sha256', $request->getContent(), $secret), $signature);
    }

    /** Messages to this number (statuses of sent ones are skipped); the person's name from the call's contacts. */
    public function events(Integration $integration, array $payload): array
    {
        if (($payload['object'] ?? '') !== 'whatsapp_business_account') {
            return [];
        }
        $events = [];
        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                $value = (array) ($change['value'] ?? []);
                if ((string) ($value['metadata']['phone_number_id'] ?? '') !== (string) $integration->setting('phone_number_id')) {
                    continue;
                }
                $names = collect((array) ($value['contacts'] ?? []))->mapWithKeys(fn ($c) => [(string) ($c['wa_id'] ?? '') => $c['profile']['name'] ?? null]);
                foreach ((array) ($value['messages'] ?? []) as $message) {
                    $from = (string) ($message['from'] ?? '');
                    $type = (string) ($message['type'] ?? 'text');
                    $text = match ($type) {
                        'text' => (string) ($message['text']['body'] ?? ''),
                        'button' => (string) ($message['button']['text'] ?? ''),
                        'interactive' => (string) ($message['interactive']['button_reply']['title'] ?? $message['interactive']['list_reply']['title'] ?? ''),
                        default => (string) ($message[$type]['caption'] ?? ''),
                    };
                    $events[] = [
                        'platform' => 'whatsapp', 'person' => $from, 'name' => $names[$from] ?? null, 'picture' => null,
                        // The number, shown beside the name.
                        'username' => $from !== '' ? '+'.$from : null,
                        'mid' => (string) ($message['id'] ?? ''), 'text' => trim($text),
                        'attachments' => in_array($type, ['text', 'button', 'interactive'], true) ? [] : [['type' => $type, 'url' => null]],
                        'echo' => false,
                        'at' => isset($message['timestamp']) ? Carbon::createFromTimestamp((int) $message['timestamp']) : now(),
                    ];
                }
            }
        }

        return $events;
    }

    public function send(Integration $integration, string $recipient, string $text, bool $tagged): ?string
    {
        $answer = $this->graph($integration, 'POST', '/'.$integration->setting('phone_number_id').'/messages', [
            'messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => $recipient,
            'type' => 'text', 'text' => ['body' => $text, 'preview_url' => false],
        ]);

        return $answer['messages'][0]['id'] ?? null;
    }

    /** Free-form replies for 24 hours after the person's last message. */
    public function window(Integration $integration, object $contact): array
    {
        $until = $contact->last_incoming_at ? Carbon::parse($contact->last_incoming_at)->addHours(24) : null;
        $open = $until?->isFuture() ?? false;

        return [$open, false, $open ? $until->toIso8601String() : null];
    }

    public function partLength(string $platform): int
    {
        return 4096;
    }

    /**
     * The approved templates of the business account, read from Meta (kept a few minutes):
     * name, language, category, the body text and its variables ({{1}} or {{name}}).
     *
     * @return list<array{name: string, language: string, category: string, body: string, variables: list<string>}>
     */
    public function templates(Integration $integration): array
    {
        $waba = (string) $integration->setting('waba_id');
        throw_if($waba === '', RuntimeException::class, __('Fill in the WhatsApp Business Account ID on the WhatsApp connection to use templates.'));

        return Cache::remember('wa-templates:'.(CustomerSchema::current()?->code ?? '').':'.$integration->id.':'.$waba, now()->addMinutes(5), function () use ($integration, $waba) {
            $rows = $this->graph($integration, 'GET', '/'.$waba.'/message_templates', ['fields' => 'name,language,status,category,components', 'limit' => 250])['data'] ?? [];

            return collect($rows)->where('status', 'APPROVED')->map(function (array $t) {
                $body = (string) (collect($t['components'] ?? [])->firstWhere('type', 'BODY')['text'] ?? '');

                return ['name' => (string) $t['name'], 'language' => (string) $t['language'], 'category' => (string) ($t['category'] ?? ''), 'body' => $body, 'variables' => self::variables($body)];
            })->sortBy(['name', 'language'])->values()->all();
        });
    }

    /** One approved template by name and language. */
    public function template(Integration $integration, string $name, string $language): array
    {
        return collect($this->templates($integration))->first(fn ($t) => $t['name'] === $name && $t['language'] === $language)
            ?? throw new RuntimeException(__('There is no approved template :name (:language).', ['name' => $name, 'language' => $language]));
    }

    /**
     * Sends an approved template with its body variables filled in, in their order.
     *
     * @param  list<string>  $values
     */
    public function sendTemplate(Integration $integration, string $to, array $template, array $values): ?string
    {
        $parameters = [];
        foreach ($template['variables'] as $i => $variable) {
            $text = trim((string) ($values[$i] ?? ''));
            throw_if($text === '', RuntimeException::class, __('Fill in the template’s variable :name.', ['name' => $variable]));
            // Named variables go by name; numbered ones by their place.
            $parameters[] = ['type' => 'text', 'text' => mb_substr($text, 0, 1000)] + (ctype_digit($variable) ? [] : ['parameter_name' => $variable]);
        }
        $answer = $this->graph($integration, 'POST', '/'.$integration->setting('phone_number_id').'/messages', [
            'messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => $to, 'type' => 'template',
            'template' => ['name' => $template['name'], 'language' => ['code' => $template['language']]] + ($parameters ? ['components' => [['type' => 'body', 'parameters' => $parameters]]] : []),
        ]);

        return $answer['messages'][0]['id'] ?? null;
    }

    /** @return list<string> the template body's variables, in order of first use */
    public static function variables(string $body): array
    {
        preg_match_all('/\{\{\s*([A-Za-z0-9_]+)\s*\}\}/', $body, $m);

        return array_values(array_unique($m[1]));
    }

    /** @param  list<string>  $values */
    public static function render(array $template, array $values): string
    {
        $by = array_combine($template['variables'], array_map(fn ($i) => (string) ($values[$i] ?? ''), array_keys($template['variables']))) ?: [];

        return preg_replace_callback('/\{\{\s*([A-Za-z0-9_]+)\s*\}\}/', fn ($m) => $by[$m[1]] ?? $m[0], $template['body']);
    }

    /**
     * A phone number as WhatsApp wants it (digits with the country code), or null when it is
     * not one: a short local number gets the connection's country code.
     */
    public static function phone(?string $raw, ?string $countryCode): ?string
    {
        $raw = trim((string) $raw);
        $digits = preg_replace('/\D/', '', $raw);
        if (str_starts_with($raw, '00')) {
            $digits = substr($digits, 2);
        } elseif (! str_starts_with($raw, '+') && strlen($digits) <= 8 && $countryCode) {
            $digits = $countryCode.$digits;
        }

        return strlen($digits) >= 8 && strlen($digits) <= 15 ? $digits : null;
    }

    /** @return array<string, mixed> */
    private function graph(Integration $integration, string $method, string $path, array $data = []): array
    {
        $http = Http::timeout(20)->acceptJson()->withToken((string) $integration->secret('access_token'));
        try {
            $response = $method === 'GET' ? $http->get(MetaMessaging::GRAPH.$path, $data) : $http->asJson()->post(MetaMessaging::GRAPH.$path, $data);
        } catch (ConnectionException) {
            throw new RuntimeException(__('Meta could not be reached.'));
        }
        if ($response->failed()) {
            // 131047: more than 24 hours since the person wrote; only a template may be sent.
            throw new RuntimeException((int) $response->json('error.code') === 131047
                ? __('More than 24 hours have passed since they last wrote. WhatsApp only allows approved templates now.')
                : __('WhatsApp: :message', ['message' => Str::limit((string) ($response->json('error.message') ?? $response->status()), 300)]));
        }

        return $response->json() ?? [];
    }
}
