<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The email "Forgot password?" sends: a link to the frontend's Set password page, good for as
 * long as the users password broker allows (an hour).
 */
class ResetPasswordLink extends Notification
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
            ->subject(__('Reset your password for :app', ['app' => $app]))
            ->greeting(__('Hello :name,', ['name' => $notifiable->name]))
            ->line(__('Someone asked to reset the password for your :app account.', ['app' => $app]))
            ->action(__('Choose a new password'), $this->url)
            ->line(__('The link works for :minutes minutes.', ['minutes' => (int) config('auth.passwords.users.expire')]))
            ->line(__("If you didn't ask for this, you can ignore this email: your password stays as it is."));
    }
}
