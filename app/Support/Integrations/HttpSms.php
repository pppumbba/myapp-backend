<?php

namespace App\Support\Integrations;

use App\Models\Integration;
use App\Support\Sms;

/** The company's own SMS gateway with an HTTP API (most local providers), like SMS_DRIVER=http. */
class HttpSms extends Provider implements SmsProvider
{
    public function key(): string
    {
        return 'sms_http';
    }

    public function kind(): string
    {
        return 'sms';
    }

    public function label(): string
    {
        return 'SMS gateway (HTTP)';
    }

    public function description(): string
    {
        return 'Send your text messages through any SMS provider that has an HTTP API.';
    }

    public function fields(): array
    {
        return [
            ['key' => 'url', 'label' => 'Address', 'type' => 'text', 'required' => true, 'placeholder' => 'https://sms.example.com/send?to={to}&text={text}', 'help' => '{to}, {text} and {from} are filled in.'],
            ['key' => 'method', 'label' => 'Method', 'type' => 'select', 'options' => ['POST', 'GET'], 'default' => 'POST'],
            ['key' => 'body', 'label' => 'JSON body', 'type' => 'textarea', 'placeholder' => '{"to": "{to}", "message": "{text}"}', 'help' => 'Optional. {to}, {text} and {from} are filled in.'],
            ['key' => 'headers', 'label' => 'Headers', 'type' => 'secret', 'placeholder' => '{"Authorization": "Bearer …"}', 'help' => 'Optional JSON object, e.g. your API key.'],
            ['key' => 'from', 'label' => 'Sender', 'type' => 'text'],
            ['key' => 'id_path', 'label' => 'Message id in the reply', 'type' => 'text', 'placeholder' => 'data.id', 'help' => 'Optional dot path into the JSON reply.'],
        ];
    }

    public function testTo(): ?array
    {
        return ['label' => 'Phone number', 'placeholder' => '+976 9911 2233', 'required' => true];
    }

    public function test(Integration $integration, ?string $to): string
    {
        Sms::send((string) $to, __('Test message from :app.', ['app' => config('app.name')]), $integration);

        return __('Sent.');
    }

    public function send(Integration $integration, string $to, string $text): ?string
    {
        return Sms::http($to, $text, (string) $integration->setting('from', ''), [
            'url' => $integration->setting('url'),
            'method' => $integration->setting('method', 'POST'),
            'body' => $integration->setting('body'),
            'headers' => $integration->secret('headers'),
            'id_path' => $integration->setting('id_path'),
        ]);
    }
}
