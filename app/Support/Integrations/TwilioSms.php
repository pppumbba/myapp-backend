<?php

namespace App\Support\Integrations;

use App\Models\Integration;
use App\Support\Sms;

/** The company's own Twilio account for text messages. */
class TwilioSms extends Provider implements SmsProvider
{
    public function key(): string
    {
        return 'sms_twilio';
    }

    public function kind(): string
    {
        return 'sms';
    }

    public function label(): string
    {
        return 'Twilio SMS';
    }

    public function description(): string
    {
        return 'Send your text messages through your own Twilio account and number.';
    }

    public function fields(): array
    {
        return [
            ['key' => 'account_sid', 'label' => 'Account SID', 'type' => 'text', 'required' => true, 'placeholder' => 'AC…'],
            ['key' => 'auth_token', 'label' => 'Auth token', 'type' => 'secret', 'required' => true],
            ['key' => 'from', 'label' => 'Sender', 'type' => 'text', 'required' => true, 'placeholder' => '+15551234567', 'help' => 'Your Twilio number, or an approved sender name.'],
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
        return Sms::twilio($to, $text, (string) $integration->setting('from', ''), (string) $integration->setting('account_sid', ''), (string) $integration->secret('auth_token'));
    }
}
