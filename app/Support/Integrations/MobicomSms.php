<?php

namespace App\Support\Integrations;

use App\Models\Integration;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Text messages to Mobicom numbers through Mobicom's own gateway: plain HTTP with a username and service name. */
class MobicomSms extends MongolianOperator
{
    public function operator(): string
    {
        return 'mobicom';
    }

    public function description(): string
    {
        return 'Send text messages to Mobicom numbers through your own contract with Mobicom.';
    }

    public function fields(): array
    {
        return [
            ['key' => 'url', 'label' => 'Address', 'type' => 'text', 'required' => true, 'placeholder' => 'http://203.0.113.10:8080', 'help' => 'From Mobicom’s account letter. Mobicom registers this server’s address on request. Its gateway is plain HTTP: messages are not encrypted.'],
            ['key' => 'username', 'label' => 'Username', 'type' => 'secret', 'required' => true],
            ['key' => 'service', 'label' => 'Service name', 'type' => 'text', 'required' => true],
            ['key' => 'from', 'label' => 'Sender number', 'type' => 'text', 'required' => true],
        ];
    }

    public function check(array $settings, array $secrets): array
    {
        return self::addresses($settings, ['url']);
    }

    protected function deliver(Integration $integration, string $number, string $text): void
    {
        $response = $this->call(fn () => Http::timeout(20)->get($this->setting($integration, 'url').'/smsmt/mt', [
            'servicename' => $this->setting($integration, 'service'), 'username' => (string) $integration->secret('username'),
            'from' => $this->setting($integration, 'from'), 'to' => $number, 'msg' => $text,
        ]));
        throw_unless($response->successful() && preg_match('/^\s*sent\b/i', $response->body()), RuntimeException::class, 'Mobicom: '.$this->said($response));
    }
}
