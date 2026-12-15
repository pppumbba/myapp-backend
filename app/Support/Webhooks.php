<?php

namespace App\Support;

use App\Http\Controllers\Api\V1\MetaDataController;
use App\Jobs\DeliverWebhook;
use App\Models\ApiWebhook;
use App\Models\Meta;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Tells other apps about record changes: each API key's webhooks (ApiWebhook) that listen for the
 * event, through a resource (grid or form meta) of the table that changed, get a signed POST.
 * The record is sent as the key would read it through that resource (MetaDataController), so a
 * webhook never shows more than the key could fetch. Deliveries are queued (DeliverWebhook).
 *
 * Each delivery carries X-Webhook-Id, X-Webhook-Event and X-Webhook-Signature:
 * "t={unix time},v1={hex HMAC-SHA256 of "{t}.{body}" with the webhook's secret}".
 */
class Webhooks
{
    /** A record of $table was created, updated or deleted ($event without "record."). */
    public static function recordChanged(string $table, string $event, int $id, ?object $before = null, ?int $statusId = null): void
    {
        $customer = CustomerSchema::current();
        if (! $customer) {
            return;
        }
        try {
            $hooks = ApiWebhook::with('token')->where('customer_id', $customer->id)->where('is_active', true)->get()
                ->filter(fn (ApiWebhook $hook) => in_array("record.{$event}", $hook->events, true));
            if ($hooks->isEmpty()) {
                return;
            }
            $metas = Meta::whereIn('id', $hooks->pluck('meta_ids')->flatten()->unique()->all())->get()
                ->filter(fn (Meta $meta) => strcasecmp(trim((string) GridReuse::origin($meta)->table_name), $table) === 0)->keyBy('id');
            foreach ($hooks as $hook) {
                foreach ($hook->meta_ids as $metaId) {
                    $meta = $metas->get((int) $metaId);
                    if ($meta && $hook->token && ApiClients::canRead($hook->token, $meta->id)) {
                        self::send($hook, $meta, "record.{$event}", $id, $before, $statusId);
                    }
                }
            }
        } catch (Throwable $e) {
            // A webhook must never stop the save that set it off.
            Log::warning('Webhooks could not be queued: '.$e->getMessage());
        }
    }

    /** Queues one delivery: the record as the key reads it through $meta. */
    private static function send(ApiWebhook $hook, Meta $meta, string $event, int $id, ?object $before, ?int $statusId): void
    {
        $user = $hook->token->tokenable;
        if (! $user instanceof User || ! Access::canReadRecords($user, $meta)) {
            return;
        }
        $record = null;
        if ($event !== 'record.deleted') {
            try {
                $record = MetaDataController::recordAs($user, $meta, $id);
            } catch (Throwable) {
                // Hidden from the key (a status it may not see, a record scoped to others): no delivery.
                return;
            }
        }

        $payload = array_filter([
            'id' => (string) Str::uuid(),
            'event' => $event,
            'resource' => ApiClients::resourceName($meta),
            'record_id' => $id,
            'status_id' => $statusId,
            'occurred_at' => Carbon::now()->toIso8601String(),
            'data' => $record,
        ], fn ($value) => $value !== null);

        DeliverWebhook::dispatch($hook->id, $payload);
    }

    /** The test event a new webhook (or POST /v1/webhooks/{id}/ping) sends. */
    public static function ping(ApiWebhook $hook): void
    {
        DeliverWebhook::dispatch($hook->id, [
            'id' => (string) Str::uuid(),
            'event' => 'ping',
            'occurred_at' => Carbon::now()->toIso8601String(),
        ]);
    }

    /** The signature header for $body, sent at $time. */
    public static function signature(string $secret, string $body, int $time): string
    {
        return 't='.$time.',v1='.hash_hmac('sha256', $time.'.'.$body, $secret);
    }

    /** A new secret for signing a webhook's deliveries. */
    public static function newSecret(): string
    {
        return 'whsec_'.Str::random(40);
    }

    /**
     * Whether the server may call this address: https, and every address its host resolves to is
     * on the public internet. Checked when a webhook is saved and again before each delivery, as
     * a name can be pointed elsewhere in between.
     */
    public static function isSafeUrl(string $url): bool
    {
        return self::safeAddresses($url) !== null;
    }

    /**
     * The addresses a delivery to $url may connect to (an empty list: any, on a local machine that
     * allows private hosts), or null when the address is refused. Deliveries connect to these very
     * addresses (DeliverWebhook), so the name can't be pointed elsewhere after the check.
     *
     * @return list<string>|null
     */
    public static function safeAddresses(string $url): ?array
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        if ($host === '' || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        if (config('api.webhooks.allow_private_hosts')) {
            return in_array($scheme, ['http', 'https'], true) ? [] : null;
        }
        if ($scheme !== 'https' || $host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.internal') || str_ends_with($host, '.local')) {
            return null;
        }
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : self::resolve($host);
        if ($ips === []) {
            return null;
        }
        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return null;
            }
        }

        return $ips;
    }

    /**
     * The IPv4 and IPv6 addresses a host name resolves to.
     *
     * @return list<string>
     */
    private static function resolve(string $host): array
    {
        $ips = gethostbynamel($host) ?: [];
        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
            if (isset($record['ipv6'])) {
                $ips[] = $record['ipv6'];
            }
        }

        return array_values(array_unique($ips));
    }

    /**
     * How a webhook shows to its key and to administrators: never its secret.
     *
     * @return array<string, mixed>
     */
    public static function present(ApiWebhook $hook): array
    {
        $codes = Meta::whereIn('id', $hook->meta_ids)->orderBy('code')->pluck('code')->all();

        return [
            'id' => $hook->id,
            'url' => $hook->url,
            'events' => $hook->events,
            'resources' => $codes,
            'is_active' => $hook->is_active,
            'failure_count' => $hook->failure_count,
            'last_delivered_at' => $hook->last_delivered_at?->toIso8601String(),
            'last_failed_at' => $hook->last_failed_at?->toIso8601String(),
            'last_error' => $hook->last_error,
            'created_at' => $hook->created_at?->toIso8601String(),
        ];
    }
}
