<?php

namespace App\Support\Integrations;

use App\Models\Integration;
use App\Support\Sms;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Text messages through the Mongolian operators' own gateways, each reached with the company's
 * own contract with it: a number goes to its operator by the national numbering plan (CRC).
 * Each gateway delivers only to its own subscribers and allows calls only from the server
 * addresses registered with it; none returns delivery reports or message ids. Their shapes
 * follow the operators' manuals as the open-source mn-sms package describes them (unverified
 * against a live account): Unitel JSON over HTTPS with an API key, Mobicom plain HTTP with
 * username and service name, Skytel HTTPS with a registration id (160 characters a message),
 * G-Mobile Kannel over HTTP (160 characters). ONDO publishes no gateway: its address and
 * format are filled in like the HTTP SMS connection, from what ONDO (or a reseller) gives.
 */
class MongolianOperators extends Provider implements SmsProvider
{
    public const OPERATORS = ['unitel' => 'Unitel', 'mobicom' => 'Mobicom', 'skytel' => 'Skytel', 'gmobile' => 'G-Mobile', 'ondo' => 'ONDO'];

    /**
     * Number blocks per operator, as [first, last] of the 8-digit number (CRC numbering plan,
     * 2026). Numbers moved by number portability are not followed.
     */
    private const RANGES = [
        'unitel' => [[80000000, 80999999], [86000000, 86999999], [88000000, 88999999], [89000000, 89999999], [50000000, 50499999], [55000000, 55499999]],
        'mobicom' => [[99000000, 99999999], [95000000, 95999999], [94000000, 94999999], [85000000, 85999999], [50500000, 50999999], [55500000, 55999999]],
        'skytel' => [[91000000, 91999999], [90000000, 90999999], [96000000, 96999999], [69000000, 69099999], [69600000, 69699999], [69900000, 69999999]],
        'gmobile' => [[98000000, 98199999], [98800000, 98999999], [93000000, 93199999], [97000000, 97199999], [83000000, 83199999], [87000000, 87119999]],
        'ondo' => [[60000000, 60509999], [60600000, 60709999], [66000000, 66199999], [66600000, 66699999], [66900000, 66999999], [81810000, 81819999]],
    ];

    /** Skytel and G-Mobile take at most this many characters a message and don't split. */
    private const SHORT = 160;

    public function key(): string
    {
        return 'sms_mn';
    }

    public function kind(): string
    {
        return 'sms';
    }

    public function label(): string
    {
        return 'Mongolian operators';
    }

    public function description(): string
    {
        return 'Unitel, Mobicom, Skytel, G-Mobile and ONDO’s own gateways, each number sent through its operator. Fill in the operators you have a contract with.';
    }

    public function fields(): array
    {
        return [
            ['key' => 'unitel_key', 'label' => 'Unitel API key', 'type' => 'secret', 'help' => 'Unitel portal → Settings → API key. Add this server’s address under Hosts there.'],
            ['key' => 'unitel_url', 'label' => 'Unitel address', 'type' => 'text', 'default' => 'https://pn.unitel.mn/api/message/send/sms'],
            ['key' => 'mobicom_url', 'label' => 'Mobicom address', 'type' => 'text', 'placeholder' => 'http://203.0.113.10:8080', 'help' => 'From Mobicom’s account letter. Mobicom registers this server’s address on request. Its gateway is plain HTTP: messages are not encrypted.'],
            ['key' => 'mobicom_username', 'label' => 'Mobicom username', 'type' => 'secret'],
            ['key' => 'mobicom_service', 'label' => 'Mobicom service name', 'type' => 'text'],
            ['key' => 'mobicom_from', 'label' => 'Mobicom sender number', 'type' => 'text'],
            ['key' => 'skytel_id', 'label' => 'Skytel registration id', 'type' => 'secret', 'help' => 'Skytel portal. Add this server’s address under Allowed IP List there. At most 160 characters a message.'],
            ['key' => 'skytel_from', 'label' => 'Skytel sender number', 'type' => 'text'],
            ['key' => 'skytel_url', 'label' => 'Skytel address', 'type' => 'text', 'default' => 'https://smsgw.skytel.mn/SMSGW-war'],
            ['key' => 'gmobile_username', 'label' => 'G-Mobile username', 'type' => 'text', 'help' => 'G-Mobile registers this server’s address on request. Plain HTTP; at most 160 characters a message.'],
            ['key' => 'gmobile_password', 'label' => 'G-Mobile password', 'type' => 'secret'],
            ['key' => 'gmobile_from', 'label' => 'G-Mobile sender number', 'type' => 'text'],
            ['key' => 'gmobile_url', 'label' => 'G-Mobile address', 'type' => 'text', 'default' => 'http://sms-special.gmobile.mn/cgi-bin/sendsms'],
            ['key' => 'ondo_url', 'label' => 'ONDO address', 'type' => 'text', 'placeholder' => 'https://sms.example.mn/send?to={to}&text={text}', 'help' => 'ONDO publishes no gateway: fill in the address ONDO or your SMS reseller gives. {to} (8 digits), {text} and {from} are filled in.'],
            ['key' => 'ondo_method', 'label' => 'ONDO method', 'type' => 'select', 'options' => ['POST', 'GET'], 'default' => 'POST'],
            ['key' => 'ondo_body', 'label' => 'ONDO JSON body', 'type' => 'textarea', 'placeholder' => '{"to": "{to}", "message": "{text}"}', 'help' => 'Optional. {to}, {text} and {from} are filled in.'],
            ['key' => 'ondo_headers', 'label' => 'ONDO headers', 'type' => 'secret', 'placeholder' => '{"Authorization": "Bearer …"}', 'help' => 'Optional JSON object, e.g. the API key.'],
            ['key' => 'ondo_from', 'label' => 'ONDO sender number', 'type' => 'text'],
            ['key' => 'ondo_ok', 'label' => 'ONDO success text', 'type' => 'text', 'placeholder' => 'OK', 'help' => 'Optional. Taken as sent only when the answer contains this; else any 2xx answer.'],
        ];
    }

    public function check(array $settings, array $secrets): array
    {
        $errors = [];
        foreach (['unitel_url', 'mobicom_url', 'skytel_url', 'gmobile_url', 'ondo_url'] as $key) {
            $settings[$key] = rtrim(trim((string) ($settings[$key] ?? '')), '/') ?: null;
            if ($settings[$key] && ! preg_match('#^https?://[^\s/]+#i', $settings[$key])) {
                $errors["settings.{$key}"] = __('An address starts with http:// or https://.');
            }
        }
        $filled = fn (string $key) => trim((string) ($settings[$key] ?? $secrets[$key] ?? '')) !== '';
        $need = [
            'mobicom' => ['mobicom_url', 'mobicom_username', 'mobicom_service', 'mobicom_from'],
            'skytel' => ['skytel_id', 'skytel_from'],
            'gmobile' => ['gmobile_username', 'gmobile_password', 'gmobile_from'],
        ];
        foreach ($need as $keys) {
            $some = array_filter($keys, $filled);
            if ($some && count($some) < count($keys)) {
                foreach (array_diff($keys, $some) as $key) {
                    $errors[(in_array($key, ['mobicom_username', 'skytel_id', 'gmobile_password'], true) ? 'secrets.' : 'settings.').$key] = __('Fill this in too, or leave this operator empty.');
                }
            }
        }
        if (! $errors && ! $this->configured($settings, $secrets)) {
            $errors['secrets.unitel_key'] = __('Fill in at least one operator.');
        }
        if (trim((string) ($secrets['ondo_headers'] ?? '')) !== '' && ! is_array(json_decode((string) $secrets['ondo_headers'], true))) {
            $errors['secrets.ondo_headers'] = __('Headers are a JSON object, like {"Authorization": "Bearer …"}.');
        }

        return [$settings, $errors];
    }

    public function testTo(): ?array
    {
        return ['label' => 'Phone number', 'placeholder' => '9911 2233', 'required' => true];
    }

    public function test(Integration $integration, ?string $to): string
    {
        $number = self::local((string) $to);
        $operator = self::operator($number) ?? throw new RuntimeException(__(':number is not on a Mongolian operator’s numbers.', ['number' => $to]));
        Sms::send((string) $to, __('Test message from :app.', ['app' => config('app.name')]), $integration);

        return __('Sent through :operator. Its gateway took it; it doesn’t say whether the phone got it.', ['operator' => self::OPERATORS[$operator]]);
    }

    public function send(Integration $integration, string $to, string $text): ?string
    {
        $number = self::local($to);
        $operator = self::operator($number) ?? throw new RuntimeException(__(':number is not on a Mongolian operator’s numbers.', ['number' => $to]));
        $s = fn (string $key) => trim((string) ($integration->setting($key) ?? ''));
        $secret = fn (string $key) => trim((string) ($integration->secret($key) ?? ''));
        throw_unless($this->configured($integration->settings ?? [], [
            'unitel_key' => $secret('unitel_key'), 'mobicom_username' => $secret('mobicom_username'), 'skytel_id' => $secret('skytel_id'), 'gmobile_password' => $secret('gmobile_password'),
        ], $operator), RuntimeException::class, __(':number is a :operator number, and this connection has no :operator contract filled in.', ['number' => $to, 'operator' => self::OPERATORS[$operator]]));

        foreach (in_array($operator, ['skytel', 'gmobile'], true) ? self::parts($text, self::SHORT) : [$text] as $part) {
            match ($operator) {
                'unitel' => $this->unitel($s('unitel_url') ?: 'https://pn.unitel.mn/api/message/send/sms', $secret('unitel_key'), $number, $part),
                'mobicom' => $this->mobicom($s('mobicom_url'), $secret('mobicom_username'), $s('mobicom_service'), $s('mobicom_from'), $number, $part),
                'skytel' => $this->skytel($s('skytel_url') ?: 'https://smsgw.skytel.mn/SMSGW-war', $secret('skytel_id'), $s('skytel_from'), $number, $part),
                'ondo' => $this->ondo($integration, $number, $part),
                'gmobile' => $this->gmobile($s('gmobile_url') ?: 'http://sms-special.gmobile.mn/cgi-bin/sendsms', $s('gmobile_username'), $secret('gmobile_password'), $s('gmobile_from'), $number, $part),
            };
        }

        // No gateway gives a message id.
        return null;
    }

    /** A phone number as its 8 digits (without +976), or an exception when it isn't a Mongolian one. */
    public static function local(string $to): string
    {
        $digits = preg_replace('/\D/', '', $to);
        if (strlen($digits) === 13 && str_starts_with($digits, '00976')) {
            $digits = substr($digits, 5);
        } elseif (strlen($digits) === 11 && str_starts_with($digits, '976')) {
            $digits = substr($digits, 3);
        }
        throw_unless(strlen($digits) === 8, RuntimeException::class, __(':number is not a Mongolian phone number.', ['number' => $to]));

        return $digits;
    }

    /** The operator whose block an 8-digit number is in, or null. */
    public static function operator(string $number): ?string
    {
        $n = (int) $number;
        foreach (self::RANGES as $operator => $ranges) {
            foreach ($ranges as [$first, $last]) {
                if ($n >= $first && $n <= $last) {
                    return $operator;
                }
            }
        }

        return null;
    }

    /** Whether any operator, or this one, has its details filled in. */
    private function configured(array $settings, array $secrets, ?string $operator = null): bool
    {
        $has = fn (string $key) => trim((string) ($secrets[$key] ?? $settings[$key] ?? '')) !== '';
        $ready = [
            'unitel' => $has('unitel_key'),
            'mobicom' => $has('mobicom_username') && $has('mobicom_url'),
            'skytel' => $has('skytel_id'),
            'gmobile' => $has('gmobile_password') && $has('gmobile_username'),
            'ondo' => $has('ondo_url'),
        ];

        return $operator ? $ready[$operator] : in_array(true, $ready, true);
    }

    /** @return list<string> the text in pieces of at most $length characters, cut at spaces where it can */
    private static function parts(string $text, int $length): array
    {
        $parts = [];
        while (mb_strlen($text) > $length) {
            $cut = mb_strrpos(mb_substr($text, 0, $length), ' ') ?: $length;
            $parts[] = rtrim(mb_substr($text, 0, $cut));
            $text = ltrim(mb_substr($text, $cut));
        }

        return [...$parts, $text];
    }

    private function unitel(string $url, string $key, string $to, string $text): void
    {
        // The key goes in the query (enc), as Unitel asks; JSON keeps Cyrillic intact.
        $response = $this->call(fn () => Http::timeout(20)->acceptJson()->asJson()->post($url.'?'.http_build_query(['enc' => $key]), ['to' => $to, 'message' => $text]), 'Unitel');
        throw_unless($response->successful(), RuntimeException::class, 'Unitel: '.$this->said($response));
    }

    private function mobicom(string $base, string $username, string $service, string $from, string $to, string $text): void
    {
        $response = $this->call(fn () => Http::timeout(20)->get($base.'/smsmt/mt', ['servicename' => $service, 'username' => $username, 'from' => $from, 'to' => $to, 'msg' => $text]), 'Mobicom');
        throw_unless($response->successful() && preg_match('/^\s*sent\b/i', $response->body()), RuntimeException::class, 'Mobicom: '.$this->said($response));
    }

    private function skytel(string $base, string $id, string $from, string $to, string $text): void
    {
        $path = preg_match('/[^\x00-\x7F]/', $text) ? '/unicode' : '/pushsms';
        $response = $this->call(fn () => Http::timeout(25)->get($base.$path, ['id' => $id, 'src' => $from, 'dest' => $to, 'text' => $text]), 'Skytel');
        if ($response->successful() && preg_match('/^\s*ok\b/i', $response->body())) {
            return;
        }
        $code = preg_match('/ERROR:\s*(\d+)/i', $response->body(), $m) ? (int) $m[1] : 0;
        throw new RuntimeException('Skytel: '.match ($code) {
            202 => __('not signed in: the registration id is wrong, or this server’s address isn’t on its Allowed IP List.'),
            203 => __('the account is switched off.'),
            206 => __('the number is not a Skytel one (maybe moved to another operator).'),
            102, 207 => __('the sender number is not this account’s.'),
            103 => __('the number was refused.'),
            default => $this->said($response),
        });
    }

    private function gmobile(string $url, string $username, string $password, string $from, string $to, string $text): void
    {
        $response = $this->call(fn () => Http::timeout(20)->get($url, ['username' => $username, 'password' => $password, 'from' => $from, 'to' => $to, 'text' => $text]), 'G-Mobile');
        if ($response->successful() && preg_match('/^\s*0:\s*accepted\b/i', $response->body())) {
            return;
        }
        throw new RuntimeException('G-Mobile: '.match (strtolower(trim($response->body()))) {
            'error2' => __('the sender number is not this account’s.'),
            'error3' => __('this server’s address is not allowed; ask G-Mobile to register it.'),
            'error4' => __('the account may not send now.'),
            'error5' => __('the number was refused.'),
            default => $this->said($response),
        });
    }

    /** ONDO through the address filled in, like the HTTP SMS connection; the success text, when set, must be in the answer. */
    private function ondo(Integration $integration, string $to, string $text): void
    {
        $url = (string) $integration->setting('ondo_url');
        $values = ['{to}' => $to, '{text}' => $text, '{from}' => (string) ($integration->setting('ondo_from') ?? '')];
        $request = Http::timeout(20)->withHeaders(json_decode((string) $integration->secret('ondo_headers'), true) ?: []);
        $method = strtoupper((string) ($integration->setting('ondo_method') ?: 'POST'));
        $body = trim((string) $integration->setting('ondo_body'));
        $target = strtr($url, array_map('rawurlencode', $values));
        $response = $this->call(fn () => $body === ''
            ? $request->send($method, $target)
            : $request->withBody(strtr($body, array_map(fn (string $v) => substr(json_encode($v, JSON_UNESCAPED_UNICODE), 1, -1), $values)), 'application/json')->send($method, $target), 'ONDO');
        $ok = trim((string) $integration->setting('ondo_ok'));
        throw_unless($response->successful() && ($ok === '' || str_contains(strtolower($response->body()), strtolower($ok))), RuntimeException::class, 'ONDO: '.$this->said($response));
    }

    private function call(callable $send, string $operator): Response
    {
        try {
            return $send();
        } catch (ConnectionException) {
            throw new RuntimeException(__(':operator’s gateway did not answer. It may not allow this server’s address, or it may be down.', ['operator' => $operator]));
        }
    }

    /** What the gateway answered, short, for the error. */
    private function said(Response $response): string
    {
        $body = trim(strip_tags($response->body()));

        return $body === '' ? 'HTTP '.$response->status() : Str::limit($body, 200);
    }
}
