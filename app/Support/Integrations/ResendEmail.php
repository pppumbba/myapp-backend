<?php

namespace App\Support\Integrations;

use App\Models\Integration;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Support\Facades\Mail;
use RuntimeException;

/** The company's own Resend account (its SMTP relay, so no extra package). */
class ResendEmail extends SmtpEmail
{
    public function key(): string
    {
        return 'email_resend';
    }

    public function label(): string
    {
        return 'Email (Resend)';
    }

    public function description(): string
    {
        return 'Send notification emails from your own domain through your Resend account.';
    }

    public function fields(): array
    {
        return [
            ['key' => 'api_key', 'label' => 'API key', 'type' => 'secret', 'required' => true, 'placeholder' => 're_…', 'help' => 'Your domain must be verified in Resend.'],
            ...self::senderFields(),
        ];
    }

    public function mailer(Integration $integration): Mailer
    {
        $key = $integration->secret('api_key');
        throw_if($key === null, RuntimeException::class, __('Fill in the API key.'));

        return Mail::build(['transport' => 'smtp', 'host' => 'smtp.resend.com', 'port' => 465, 'username' => 'resend', 'password' => $key, 'timeout' => 15]);
    }
}
