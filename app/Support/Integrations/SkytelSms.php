<?php

namespace App\Support\Integrations;

use App\Models\Integration;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Text messages to Skytel numbers through Skytel's own gateway: HTTPS with a registration id, 160 characters a message. */
class SkytelSms extends MongolianOperator
{
    private const URL = 'https://smsgw.skytel.mn/SMSGW-war';

    public function operator(): string
    {
        return 'skytel';
    }

    public function description(): string
    {
        return 'Send text messages to Skytel numbers through your own contract with Skytel.';
    }

    public function fields(): array
    {
        return [
            ['key' => 'registration_id', 'label' => 'Registration id', 'type' => 'secret', 'required' => true, 'help' => 'Skytel portal. Add this server’s address under Allowed IP List there. At most 160 characters a message: longer ones go in pieces.'],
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
        $path = preg_match('/[^\x00-\x7F]/', $text) ? '/unicode' : '/pushsms';
        $response = $this->call(fn () => Http::timeout(25)->get($this->setting($integration, 'url', self::URL).$path, [
            'id' => (string) $integration->secret('registration_id'), 'src' => $this->setting($integration, 'from'), 'dest' => $number, 'text' => $text,
        ]));
        if ($response->successful() && preg_match('/^\s*ok\b/i', $response->body())) {
            return;
        }
        $code = preg_match('/ERROR:\s*(\d+)/i', $response->body(), $m) ? (int) $m[1] : 0;
        throw new RuntimeException('Skytel: '.match ($code) {
            202 => __('not signed in: the registration id is wrong, or this server’s address isn’t on its Allowed IP List.'),
            203 => __('the account is switched off.'),
            206 => __('the number is not a Skytel one (maybe moved to another operator).'),
            102, 207 => __('the sender number is not this account’s.'),
            103 => __('the number was refused.'),
            default => $this->said($response),
        });
    }
}
