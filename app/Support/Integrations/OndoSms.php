<?php

namespace App\Support\Integrations;

use App\Models\Integration;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Text messages to ONDO numbers. ONDO publishes no gateway: its address and format are filled in
 * like the HTTP SMS connection, from what ONDO (or a reseller) gives.
 */
class OndoSms extends MongolianOperator
{
    public function operator(): string
    {
        return 'ondo';
    }

    public function description(): string
    {
        return 'Send text messages to ONDO numbers through the gateway ONDO or your SMS reseller gives.';
    }

    public function fields(): array
    {
        return [
            ['key' => 'url', 'label' => 'Address', 'type' => 'text', 'required' => true, 'placeholder' => 'https://sms.example.mn/send?to={to}&text={text}', 'help' => 'ONDO publishes no gateway: fill in the address ONDO or your SMS reseller gives. {to} (8 digits), {text} and {from} are filled in.'],
            ['key' => 'method', 'label' => 'Method', 'type' => 'select', 'options' => ['POST', 'GET'], 'default' => 'POST'],
            ['key' => 'body', 'label' => 'JSON body', 'type' => 'textarea', 'placeholder' => '{"to": "{to}", "message": "{text}"}', 'help' => 'Optional. {to}, {text} and {from} are filled in.'],
            ['key' => 'headers', 'label' => 'Headers', 'type' => 'secret', 'placeholder' => '{"Authorization": "Bearer …"}', 'help' => 'Optional JSON object, e.g. the API key.'],
            ['key' => 'from', 'label' => 'Sender number', 'type' => 'text'],
            ['key' => 'ok', 'label' => 'Success text', 'type' => 'text', 'placeholder' => 'OK', 'help' => 'Optional. Taken as sent only when the answer contains this; else any 2xx answer.'],
        ];
    }

    public function check(array $settings, array $secrets): array
    {
        [$settings, $errors] = self::addresses($settings, ['url']);
        if (trim((string) ($secrets['headers'] ?? '')) !== '' && ! is_array(json_decode((string) $secrets['headers'], true))) {
            $errors['secrets.headers'] = __('Headers are a JSON object, like {"Authorization": "Bearer …"}.');
        }

        return [$settings, $errors];
    }

    protected function deliver(Integration $integration, string $number, string $text): void
    {
        $values = ['{to}' => $number, '{text}' => $text, '{from}' => $this->setting($integration, 'from')];
        $request = Http::timeout(20)->withHeaders(json_decode((string) $integration->secret('headers'), true) ?: []);
        $method = strtoupper($this->setting($integration, 'method', 'POST'));
        $body = $this->setting($integration, 'body');
        $target = strtr($this->setting($integration, 'url'), array_map('rawurlencode', $values));
        $response = $this->call(fn () => $body === ''
            ? $request->send($method, $target)
            : $request->withBody(strtr($body, array_map(fn (string $v) => substr(json_encode($v, JSON_UNESCAPED_UNICODE), 1, -1), $values)), 'application/json')->send($method, $target));
        $ok = $this->setting($integration, 'ok');
        throw_unless($response->successful() && ($ok === '' || str_contains(strtolower($response->body()), strtolower($ok))), RuntimeException::class, 'ONDO: '.$this->said($response));
    }
}
