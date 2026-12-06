<?php

namespace App\Support;

use App\Models\User;
use App\Notifications\SetPasswordLink;
use Illuminate\Support\Facades\Password;
use Throwable;

/**
 * Set-password links for people an administrator adds: a token from the "invites" password
 * broker (a week to use it), emailed to them. When the email can't be sent, the link comes back
 * so the administrator can pass it on another way.
 */
class PasswordLinks
{
    /** @return array{email_sent: bool, link: ?string} */
    public static function send(User $user, ?User $by = null): array
    {
        $url = SetPasswordLink::url(Password::broker('invites')->createToken($user), $user->email);
        try {
            $user->notify(new SetPasswordLink($url, $by?->name));

            return ['email_sent' => true, 'link' => null];
        } catch (Throwable $e) {
            report($e);

            return ['email_sent' => false, 'link' => $url];
        }
    }
}
