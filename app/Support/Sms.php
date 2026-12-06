<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Sends the queued rows of sms_messages through the gateway config('sms.driver') names
 * (log, twilio or http; see config/sms.php). Each row is claimed (status sending) before it
 * goes, so two runs never send one twice. Times (send_before, sent_at) use the database clock,
 * NOW(), like the SQL that queues messages, not PHP's (UTC).
 */
class Sms
{
    /**
     * Sends up to config('sms.batch') queued messages.
     *
     * @return array{sent: int, failed: int, retry: int, expired: int}
     */
    public static function sendQueued(): array
    {
        $counts = ['sent' => 0, 'failed' => 0, 'retry' => 0, 'expired' => 0];
        $counts['expired'] = DB::table('sms_messages')->where('status', 'queued')->whereNotNull('send_before')->whereRaw('send_before < '.DbClock::sql())
            ->update(['status' => 'expired', 'updated_at' => now()]);

        $ids = DB::table('sms_messages')->where('status', 'queued')->orderBy('id')->limit(max(1, (int) config('sms.batch')))->pluck('id');
        foreach ($ids as $id) {
            if (DB::table('sms_messages')->where('id', $id)->where('status', 'queued')->update(['status' => 'sending', 'updated_at' => now()]) === 0) {
                continue;
            }
            $message = DB::table('sms_messages')->find($id);
            $driver = (string) config('sms.driver');
            try {
                $providerId = self::send($message->to_number, $message->body);
                DB::table('sms_messages')->where('id', $id)->update([
                    'status' => 'sent', 'provider' => $driver, 'provider_id' => $providerId, 'error' => null,
                    'attempts' => $message->attempts + 1, 'sent_at' => DB::raw(DbClock::sql()), 'updated_at' => DB::raw(DbClock::sql()),
                ]);
                $counts['sent']++;
            } catch (Throwable $e) {
                $attempts = $message->attempts + 1;
                $failed = $attempts >= max(1, (int) config('sms.tries'));
                DB::table('sms_messages')->where('id', $id)->update([
                    'status' => $failed ? 'failed' : 'queued', 'provider' => $driver, 'error' => mb_substr($e->getMessage(), 0, 1000),
                    'attempts' => $attempts, 'updated_at' => now(),
                ]);
                $counts[$failed ? 'failed' : 'retry']++;
            }
        }

        return $counts;
    }

    /** Sends one message; returns the gateway's id for it, or stops with an exception. */
    public static function send(string $to, string $text): ?string
    {
        $to = trim($to);
        if (! preg_match('/^\+?\d{6,15}$/', preg_replace('/[\s\-().]/', '', $to))) {
            throw new RuntimeException("\"{$to}\" is not a phone number.");
        }
        $from = (string) config('sms.from');

        return match (config('sms.driver')) {
            'log' => self::toLog($to, $text),
            'twilio' => self::twilio($to, $text, $from),
            'http' => self::http($to, $text, $from),
            default => throw new RuntimeException('SMS_DRIVER must be log, twilio or http.'),
        };
    }

    private static function toLog(string $to, string $text): string
    {
        Log::info("SMS to {$to}: {$text}");

        return 'log-'.bin2hex(random_bytes(6));
    }

    private static function twilio(string $to, string $text, string $from): ?string
    {
        $sid = (string) config('sms.twilio.sid');
        throw_if($sid === '' || $from === '', RuntimeException::class, 'Set SMS_TWILIO_SID, SMS_TWILIO_TOKEN and SMS_FROM.');
        $response = Http::asForm()->timeout(15)->withBasicAuth($sid, (string) config('sms.twilio.token'))
            ->post("https://api.twilio.com/2010-04-01/Accounts/{$sid}/Messages.json", ['To' => $to, 'From' => $from, 'Body' => $text]);
        throw_unless($response->successful(), RuntimeException::class, 'Twilio: '.($response->json('message') ?? $response->status()));

        return $response->json('sid');
    }

    private static function http(string $to, string $text, string $from): ?string
    {
        $config = config('sms.http');
        $url = (string) ($config['url'] ?? '');
        throw_if($url === '', RuntimeException::class, 'Set SMS_HTTP_URL.');
        $values = ['{to}' => $to, '{text}' => $text, '{from}' => $from];

        $url = strtr($url, array_map('rawurlencode', $values));
        $headers = json_decode((string) ($config['headers'] ?? ''), true) ?: [];
        $request = Http::timeout(15)->withHeaders($headers);
        $method = strtoupper((string) ($config['method'] ?? 'POST'));
        $body = (string) ($config['body'] ?? '');
        if ($body !== '') {
            // JSON-escaped values, without the quotes json_encode puts around a string.
            $body = strtr($body, array_map(fn (string $v) => substr(json_encode($v, JSON_UNESCAPED_UNICODE), 1, -1), $values));
            $response = $request->withBody($body, 'application/json')->send($method, $url);
        } else {
            $response = $request->send($method, $url);
        }
        throw_unless($response->successful(), RuntimeException::class, "Gateway replied {$response->status()}: ".mb_substr($response->body(), 0, 300));

        $path = (string) ($config['id_path'] ?? '');

        return $path === '' ? null : (string) data_get($response->json(), $path);
    }
}
