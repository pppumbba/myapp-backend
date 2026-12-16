<?php

namespace App\Jobs;

use App\Jobs\Middleware\InCustomer;
use App\Models\Integration;
use App\Support\CustomerSchema;
use App\Support\SocialInbox;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Sends a WhatsApp template a notification asked for (Notifier, json_config.whatsapp), in the
 * company it was asked in. Tried once: a failure is kept on the connection (its last error),
 * and a template is not sent twice.
 */
class SendWhatsAppTemplate implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public ?int $customerId;

    /** @param  list<string>  $values */
    public function __construct(public int $integrationId, public string $phone, public string $template, public string $language, public array $values)
    {
        $this->customerId = CustomerSchema::current()?->id;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new InCustomer];
    }

    public function handle(): void
    {
        $integration = Integration::whereKey($this->integrationId)->where('is_active', true)->first();
        if (! $integration) {
            return;
        }
        try {
            SocialInbox::sendTemplate($integration, $this->phone, $this->template, $this->language, $this->values, null);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
