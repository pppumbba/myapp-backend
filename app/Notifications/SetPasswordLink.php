<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The email an administrator's "Add user" (or "Send set-password link") sends: a link to the
 * frontend's Set password page, good for as long as the invites password broker allows.
 */
class SetPasswordLink extends Notification
{
    use Queueable;

    public function __construct(public string $url, public ?string $addedBy = null) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $app = (string) config('app.name');
        $days = intdiv((int) config('auth.passwords.invites.expire'), 1440);

        return (new MailMessage)
            ->subject(__('Set your password for :app', ['app' => $app]))
            ->greeting(__('Hello :name,', ['name' => $notifiable->name]))
            ->line($this->addedBy
                ? __(':name added you to :app.', ['name' => $this->addedBy, 'app' => $app])
                : __('You have an account at :app.', ['app' => $app]))
            ->line(__('Choose your password to sign in.'))
            ->action(__('Set password'), $this->url)
            ->line(__('The link works for :days days. Ask your administrator for a new one if it runs out.', ['days' => max(1, $days)]));
    }

    /** The Set password page for this token and email. */
    public static function url(string $token, string $email): string
    {
        return rtrim((string) config('app.frontend_url'), '/').'/set-password?'.http_build_query(['token' => $token, 'email' => $email]);
    }
}
