<?php

namespace App\Support\Integrations;

use App\Models\Integration;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Support\Facades\Mail;
use RuntimeException;

/** The company's own mail server (SMTP): notification emails go out from its address. */
class SmtpEmail extends Provider implements EmailProvider
{
    public function key(): string
    {
        return 'email_smtp';
    }

    public function kind(): string
    {
        return 'email';
    }

    public function label(): string
    {
        return 'Email (SMTP)';
    }

    public function description(): string
    {
        return 'Send notification emails from your own address through your mail server (Gmail, Outlook, your host…).';
    }

    public function fields(): array
    {
        return [
            ['key' => 'host', 'label' => 'Server', 'type' => 'text', 'required' => true, 'placeholder' => 'smtp.gmail.com'],
            ['key' => 'port', 'label' => 'Port', 'type' => 'number', 'default' => '587', 'help' => '587 (STARTTLS) or 465 (SSL).'],
            ['key' => 'username', 'label' => 'User name', 'type' => 'text'],
            ['key' => 'password', 'label' => 'Password', 'type' => 'secret', 'help' => 'For Gmail, an app password.'],
            ...self::senderFields(),
        ];
    }

    /** The From address and name every email provider asks for. */
    public static function senderFields(): array
    {
        return [
            ['key' => 'from_address', 'label' => 'From address', 'type' => 'text', 'required' => true, 'placeholder' => 'hello@yourcompany.com'],
            ['key' => 'from_name', 'label' => 'From name', 'type' => 'text', 'placeholder' => 'Your company'],
        ];
    }

    public function testTo(): ?array
    {
        return ['label' => 'Send to', 'placeholder' => 'you@yourcompany.com', 'required' => true];
    }

    public function test(Integration $integration, ?string $to): string
    {
        throw_unless(filter_var($to, FILTER_VALIDATE_EMAIL), RuntimeException::class, __('Enter an email address to send the test to.'));
        $from = $this->from($integration);
        $this->mailer($integration)->raw(
            __('Your email integration in :app works.', ['app' => config('app.name')]),
            fn ($message) => $message->to($to)->from($from->address, $from->name)->subject(__('Test email from :app', ['app' => config('app.name')])),
        );

        return __('Sent. Check the inbox (and spam) of :to.', ['to' => $to]);
    }

    public function mailer(Integration $integration): Mailer
    {
        throw_if(! $integration->setting('host'), RuntimeException::class, __('Fill in the mail server.'));

        return Mail::build([
            'transport' => 'smtp',
            'host' => $integration->setting('host'),
            'port' => (int) $integration->setting('port', 587),
            'username' => $integration->setting('username'),
            'password' => $integration->secret('password'),
            'timeout' => 15,
        ]);
    }

    public function from(Integration $integration): Address
    {
        $address = (string) $integration->setting('from_address', '');
        throw_unless(filter_var($address, FILTER_VALIDATE_EMAIL), RuntimeException::class, __('Fill in a valid From address.'));

        return new Address($address, $integration->setting('from_name') ?: config('app.name'));
    }
}
