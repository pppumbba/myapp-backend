<?php

namespace App\Jobs;

use App\Models\ApiWebhook;
use App\Support\Webhooks;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Posts one webhook event (Webhooks) to its address, signed with the webhook's secret. A failure
 * is tried again later (config api.webhooks.tries and backoff); a webhook that keeps failing is
 * switched off. A webhook removed or switched off meanwhile is skipped.
 */
class DeliverWebhook implements ShouldQueue
{
    use Queueable;

    public int $tries;

    /** @param  array<string, mixed>  $payload */
    public function __construct(public int $webhookId, public array $payload)
    {
        $this->tries = (int) config('api.webhooks.tries', 5);
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return array_map('intval', (array) config('api.webhooks.backoff', [10, 60, 300, 1800]));
    }

    public function handle(): void
    {
        $hook = ApiWebhook::find($this->webhookId);
        if (! $hook || ! $hook->is_active) {
            return;
        }

        try {
            $addresses = Webhooks::safeAddresses($hook->url);
            if ($addresses === null) {
                throw new RuntimeException('The address is not on the public internet over https.');
            }
            $body = json_encode($this->payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $response = Http::timeout((int) config('api.webhooks.timeout', 10))
                ->withoutRedirecting()
                ->withOptions($this->pinned($hook->url, $addresses))
                ->withHeaders([
                    'User-Agent' => config('app.name').'-Webhooks/1.0',
                    'X-Webhook-Id' => (string) ($this->payload['id'] ?? ''),
                    'X-Webhook-Event' => (string) ($this->payload['event'] ?? ''),
                    'X-Webhook-Signature' => Webhooks::signature($hook->secret, $body, time()),
                ])
                ->withBody($body, 'application/json')
                ->post($hook->url);
            if (! $response->successful()) {
                throw new RuntimeException("The address answered HTTP {$response->status()}.");
            }
        } catch (Throwable $e) {
            $this->failedOnce($hook, $e);
            throw $e;
        }

        $hook->forceFill(['failure_count' => 0, 'last_delivered_at' => now(), 'last_error' => null])->save();
    }

    /**
     * Connects to the address that was checked, not to whatever the name resolves to a moment later.
     *
     * @param  list<string>  $addresses
     * @return array<string, mixed>
     */
    private function pinned(string $url, array $addresses): array
    {
        if ($addresses === [] || ! defined('CURLOPT_RESOLVE')) {
            return [];
        }
        $host = trim((string) parse_url($url, PHP_URL_HOST), '[]');
        $port = (int) (parse_url($url, PHP_URL_PORT) ?: 443);
        $ip = str_contains($addresses[0], ':') ? '['.$addresses[0].']' : $addresses[0];

        return ['curl' => [CURLOPT_RESOLVE => ["{$host}:{$port}:{$ip}"]]];
    }

    /** Notes the failure; past config api.webhooks.disable_after in a row, the webhook is switched off. */
    private function failedOnce(ApiWebhook $hook, Throwable $e): void
    {
        $failures = $hook->failure_count + 1;
        $hook->forceFill([
            'failure_count' => $failures,
            'last_failed_at' => now(),
            'last_error' => Str::limit($e->getMessage(), 490),
            'is_active' => $failures < (int) config('api.webhooks.disable_after', 20),
        ])->save();
    }
}
