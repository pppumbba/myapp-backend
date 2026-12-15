<?php

namespace App\Notifications;

use App\Support\SignUpLinks;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** The email signing up sends: a link that opens the rest of sign-up (see SignUpLinks). */
class SignUpLink extends Notification
{
    use Queueable;

    public function __construct(public string $url) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $app = (string) config('app.name');

        return (new MailMessage)
            ->subject(__('Finish signing up for :app', ['app' => $app]))
            ->line(__('Confirm your email to finish signing up for :app.', ['app' => $app]))
            ->action(__('Continue signing up'), $this->url)
            ->line(__('The link works for :minutes minutes.', ['minutes' => SignUpLinks::MINUTES]))
            ->line(__("If you didn't try to sign up, you can ignore this email."));
    }
}
