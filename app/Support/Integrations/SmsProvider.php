<?php

namespace App\Support\Integrations;

use App\Models\Integration;

/** A company's own SMS gateway: Sms sends through it instead of the platform's while it is switched on. */
interface SmsProvider
{
    /** Sends one text to $to (already checked to be a phone number); returns the gateway's id for it. */
    public function send(Integration $integration, string $to, string $text): ?string;
}
