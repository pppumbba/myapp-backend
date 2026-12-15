<?php

namespace App\Support;

use App\Notifications\SignUpLink;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Signing up with an email: a link is emailed to it (send) that opens the rest of sign-up; the
 * proof in the link goes with the account (emailOf), showing the address is theirs. The proof is
 * encrypted, not stored, and lasts MINUTES; one email a minute per address (in the cache).
 */
class SignUpLinks
{
    public const MINUTES = 60;

    /** Emails $email the link to finish signing up. */
    public static function send(string $email): void
    {
        $email = Str::lower($email);
        $wait = 'signup-link-wait:'.sha1($email);
        if (! Cache::add($wait, true, 60)) {
            throw ValidationException::withMessages(['email' => __('An email was just sent. Wait a minute before asking for another.')])->status(429);
        }

        try {
            Notification::route('mail', $email)->notify(new SignUpLink(self::url($email)));
        } catch (\Throwable $e) {
            report($e);
            Cache::forget($wait);
            throw ValidationException::withMessages(['email' => __('The email could not be sent. Check the address and try again.')]);
        }
    }

    /** The frontend's sign-up page, opened on its last steps for $email. */
    public static function url(string $email): string
    {
        return rtrim((string) config('app.frontend_url'), '/').'/register?'.http_build_query(['email' => $email, 'proof' => self::proofFor($email)]);
    }

    /** The proof that $email is theirs, good for MINUTES. */
    public static function proofFor(string $email): string
    {
        return Crypt::encryptString(json_encode(['email' => Str::lower($email), 'until' => now()->addMinutes(self::MINUTES)->getTimestamp()]));
    }

    /** The email a proof stands for, or null when it is forged or old. */
    public static function emailOf(?string $proof): ?string
    {
        try {
            $data = json_decode(Crypt::decryptString((string) $proof), true);
        } catch (DecryptException) {
            return null;
        }

        return is_array($data) && ($data['until'] ?? 0) >= now()->getTimestamp() ? ($data['email'] ?? null) : null;
    }
}
