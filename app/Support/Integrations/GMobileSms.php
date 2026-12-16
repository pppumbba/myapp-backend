<?php

namespace App\Support\Integrations;

use App\Models\Integration;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Text messages to G-Mobile numbers through G-Mobile's own gateway: Kannel over plain HTTP, 160 characters a message. */
class GMobileSms extends MongolianOperator
{
    private const URL = 'http://sms-special.gmobile.mn/cgi-bin/sendsms';

    public function operator(): string
    {
        return 'gmobile';
    }

    public function description(): string
    {
        return 'Send text messages to G-Mobile numbers through your own contract with G-Mobile.';
    }

    public function fields(): array
    {
        return [
            ['key' => 'username', 'label' => 'Username', 'type' => 'text', 'required' => true, 'help' => 'G-Mobile registers this server’s address on request. Plain HTTP; at most 160 characters a message: longer ones go in pieces.'],
            ['key' => 'password', 'label' => 'Password', 'type' => 'secret', 'required' => true],
            ['key' => 'from', 'label' => 'Sender number', 'type' => 'text', 'required' => true],
            ['key' => 'url', 'label' => 'Address', 'type' => 'text', 'default' => self::URL],
        ];
    }

    public function check(array $settings, array $secrets): array
    {
        return self::addresses($settings, ['url']);
    }

    protected function maxLength(): ?int
    {
        return 160;
    }

    protected function deliver(Integration $integration, string $number, string $text): void
    {
        $response = $this->call(fn () => Http::timeout(20)->get($this->setting($integration, 'url', self::URL), [
            'username' => $this->setting($integration, 'username'), 'password' => (string) $integration->secret('password'),
            'from' => $this->setting($integration, 'from'), 'to' => $number, 'text' => $text,
        ]));
        if ($response->successful() && preg_match('/^\s*0:\s*accepted\b/i', $response->body())) {
            return;
        }
        throw new RuntimeException('G-Mobile: '.match (strtolower(trim($response->body()))) {
            'error2' => __('the sender number is not this account’s.'),
            'error3' => __('this server’s address is not allowed; ask G-Mobile to register it.'),
            'error4' => __('the account may not send now.'),
            'error5' => __('the number was refused.'),
            default => $this->said($response),
        });
    }
}
