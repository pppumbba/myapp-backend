<?php

namespace App\Support\Integrations;

use App\Models\Integration;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Text messages to Unitel numbers through Unitel's own gateway: JSON over HTTPS with an API key. */
class UnitelSms extends MongolianOperator
{
    private const URL = 'https://pn.unitel.mn/api/message/send/sms';

    public function operator(): string
    {
        return 'unitel';
    }

    public function description(): string
    {
        return 'Send text messages to Unitel numbers through your own contract with Unitel.';
    }

    public function fields(): array
    {
        return [
            ['key' => 'api_key', 'label' => 'API key', 'type' => 'secret', 'required' => true, 'help' => 'Unitel portal → Settings → API key. Add this server’s address under Hosts there.'],
            ['key' => 'url', 'label' => 'Address', 'type' => 'text', 'default' => self::URL],
        ];
    }

    public function check(array $settings, array $secrets): array
    {
        return self::addresses($settings, ['url']);
    }

    protected function deliver(Integration $integration, string $number, string $text): void
    {
        $url = $this->setting($integration, 'url', self::URL);
        // The key goes in the query (enc), as Unitel asks; JSON keeps Cyrillic intact.
        $response = $this->call(fn () => Http::timeout(20)->acceptJson()->asJson()->post($url.'?'.http_build_query(['enc' => (string) $integration->secret('api_key')]), ['to' => $number, 'message' => $text]));
        throw_unless($response->successful(), RuntimeException::class, 'Unitel: '.$this->said($response));
    }
}
