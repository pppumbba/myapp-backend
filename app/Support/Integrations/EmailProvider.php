<?php

namespace App\Support\Integrations;

use App\Models\Integration;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Mail\Mailables\Address;

/** A company's own email sender: notification emails go out through it, from its address. */
interface EmailProvider
{
    public function mailer(Integration $integration): Mailer;

    public function from(Integration $integration): Address;
}
