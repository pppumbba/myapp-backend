<?php

namespace App\Support\Integrations;

use App\Models\Integration;
use App\Support\CustomerSchema;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Golomt Bank's Corporate Gateway (Open Banking Interface), read only: accounts and statements.
 * Built from an unofficial description (the openlib-dev Go SDK, after OBI 1.5.8), not checked
 * against the bank yet. The password, a checksum of each request and every response are AES-128-CBC
 * with the session key and IV the bank issues; each call names its service (X-Golomt-Service).
 */
class GolomtBank extends Provider implements BankProvider
{
    private const URLS = ['production' => 'https://openbank.golomtbank.com/api', 'test' => 'https://openapi-uat.golomtbank.com/api'];

    public function key(): string
    {
        return 'golomt_bank';
    }

    public function kind(): string
    {
        return 'bank';
    }

    public function label(): string
    {
        return 'Golomt Bank';
    }

    public function description(): string
    {
        return 'Read your Golomt Bank account statements every day through the bank’s Corporate Gateway.';
    }

    public function fields(): array
    {
        return [
            ['key' => 'environment', 'label' => 'Environment', 'type' => 'select', 'options' => ['production', 'test'], 'default' => 'production', 'help' => 'Test (the bank’s UAT) while access is set up, then production.'],
            ['key' => 'username', 'label' => 'User name', 'type' => 'text', 'required' => true, 'help' => 'Given by Golomt Bank with the Corporate Gateway contract.'],
            ['key' => 'password', 'label' => 'Password', 'type' => 'secret', 'required' => true],
            ['key' => 'register_no', 'label' => 'Company register number', 'type' => 'text', 'required' => true],
            ['key' => 'session_key', 'label' => 'Session key', 'type' => 'secret', 'required' => true, 'help' => '16 characters, issued by the bank.'],
            ['key' => 'iv_key', 'label' => 'IV key', 'type' => 'secret', 'required' => true, 'help' => '16 characters, issued by the bank.'],
        ];
    }

    public function check(array $settings, array $secrets): array
    {
        $errors = [];
        foreach (['session_key', 'iv_key'] as $key) {
            if (strlen((string) ($secrets[$key] ?? '')) !== 16) {
                $errors["secrets.{$key}"] = __('It must be exactly 16 characters.');
            }
        }

        return [$settings, $errors];
    }

    public function test(Integration $integration, ?string $to): string
    {
        Cache::forget($this->cacheKey($integration));
        $count = count($this->accounts($integration));

        return trans_choice('{0} Signed in, but no accounts came back.|{1} Signed in. Found 1 account.|[2,*] Signed in. Found :count accounts.', $count);
    }

    public function accounts(Integration $integration): array
    {
        $body = $this->call($integration, 'ACCTLST', '/v1/account/list', ['registerNo' => (string) $integration->setting('register_no')]);

        // Only current (operative) accounts have statements.
        return collect($body['operAccounts'] ?? [])
            ->filter(fn ($a) => is_array($a) && ! empty($a['accountId']))
            ->map(fn (array $a) => ['number' => (string) $a['accountId'], 'iban' => null, 'currency' => $a['currency'] ?? null, 'name' => $a['accountName'] ?? null])
            ->values()->all();
    }

    public function statement(Integration $integration, string $account, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $body = $this->call($integration, 'OPERACCTSTA', '/v1/account/operative/statement/', [
            'accountId' => $account, 'registerNo' => (string) $integration->setting('register_no'),
            'startDate' => $from->format('Y-m-d'), 'endDate' => $to->format('Y-m-d'),
        ]);

        return collect($body['statements'] ?? [])->filter(fn ($row) => is_array($row) && (isset($row['recNum']) || isset($row['tranId'])))
            ->map(fn (array $row) => [
                'ref' => (string) ($row['recNum'] ?? $row['tranId']),
                // The posted time is the reliable one (the bank's tranDate was seen 12 hours off).
                'posted_at' => KhanBank::when($row['tranPostedDate'] ?? $row['tranDate'] ?? null),
                'direction' => strtolower((string) ($row['drOrCr'] ?? '')) === 'debit' ? 'out' : 'in',
                'amount' => number_format(abs((float) ($row['tranAmount'] ?? 0)), 2, '.', ''),
                'currency' => $row['tranCrnCode'] ?? null,
                'balance' => isset($row['balance']) && is_numeric($row['balance']) ? number_format((float) $row['balance'], 2, '.', '') : null,
                'description' => $row['tranDesc'] ?? null,
                'counterparty_name' => $row['accName'] ?? null,
                'counterparty_account' => isset($row['accNum']) && $row['accNum'] !== '' ? (string) $row['accNum'] : null,
                'raw' => $row,
            ])->values()->all();
    }

    /** AES-128-CBC with PKCS#7 padding, base64, with the bank's session key and IV. */
    public static function encrypt(string $plain, string $key, string $iv): string
    {
        return base64_encode((string) openssl_encrypt($plain, 'aes-128-cbc', $key, OPENSSL_RAW_DATA, $iv));
    }

    public static function decrypt(string $cipher, string $key, string $iv): ?string
    {
        $plain = openssl_decrypt((string) base64_decode(trim($cipher), true), 'aes-128-cbc', $key, OPENSSL_RAW_DATA, $iv);

        return $plain === false ? null : $plain;
    }

    /** One service call: the body's SHA-256 (hex) encrypted as the checksum; the reply decrypted. */
    private function call(Integration $integration, string $service, string $path, array $body, bool $retried = false): array
    {
        [$key, $iv] = $this->keys($integration);
        // The exact bytes sent are the ones hashed.
        $json = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        try {
            $response = Http::timeout(60)->withoutRedirecting()->withToken($this->token($integration))
                ->withHeaders(['X-Golomt-Service' => $service, 'X-Golomt-Checksum' => self::encrypt(hash('sha256', $json), $key, $iv)])
                ->withBody($json, 'application/json;charset=UTF-8')
                ->post($this->base($integration).$path.'?client_id=&state=&scope=');
        } catch (ConnectionException) {
            throw new RuntimeException(__('Golomt Bank could not be reached.'));
        }
        if ($response->status() === 401 && ! $retried) {
            Cache::forget($this->cacheKey($integration));

            return $this->call($integration, $service, $path, $body, true);
        }
        $data = $this->read($response, $key, $iv);
        $sub = collect($data['subErrors'] ?? [])->filter(fn ($e) => is_array($e));
        if ($response->failed() || $sub->isNotEmpty()) {
            $message = $sub->map(fn (array $e) => trim(($e['code'] ?? '').' '.($e['desc'] ?? '')))->filter()->implode('; ')
                ?: ($data['message'] ?? $data['debugMessage'] ?? null) ?: 'HTTP '.$response->status();
            $hint = $response->status() === 403 ? ' '.__('The contract may not include this service; ask the bank.') : '';
            throw new RuntimeException('Golomt Bank: '.Str::limit((string) $message, 300).$hint);
        }

        return $data;
    }

    /** A reply is base64 ciphertext (errors too); plain JSON is read as it is. */
    private function read(Response $response, string $key, string $iv): array
    {
        $text = trim($response->body());
        if ($text === '') {
            return [];
        }
        $plain = str_starts_with($text, '{') ? $text : self::decrypt($text, $key, $iv);
        $data = $plain === null ? null : json_decode($plain, true);

        return is_array($data) ? $data : ['message' => __('The bank’s answer could not be read. Check the session key and IV key.')];
    }

    private function token(Integration $integration): string
    {
        $cached = Cache::get($this->cacheKey($integration));
        if (is_string($cached)) {
            return $cached;
        }
        [$key, $iv] = $this->keys($integration);
        try {
            $response = Http::timeout(30)->acceptJson()->withoutRedirecting()->withHeaders(['X-Golomt-Service' => 'LGIN'])
                ->withBody(json_encode(['name' => (string) $integration->setting('username'), 'password' => self::encrypt((string) $integration->secret('password'), $key, $iv)]), 'application/json;charset=UTF-8')
                ->post($this->base($integration).'/v1/auth/login');
        } catch (ConnectionException) {
            throw new RuntimeException(__('Golomt Bank could not be reached.'));
        }
        $data = $this->read($response, $key, $iv);
        $token = $data['token'] ?? null;
        if ($response->failed() || ! is_string($token) || $token === '') {
            throw new RuntimeException($response->status() === 401 ? __('Golomt Bank refused the user name or password.') : 'Golomt Bank: '.($data['message'] ?? 'HTTP '.$response->status()));
        }
        $seconds = (int) ($data['expiresIn'] ?? 300);
        Cache::put($this->cacheKey($integration), $token, now()->addSeconds(max(30, $seconds - 60)));

        return $token;
    }

    /** @return array{0: string, 1: string} */
    private function keys(Integration $integration): array
    {
        $key = (string) $integration->secret('session_key');
        $iv = (string) $integration->secret('iv_key');
        throw_unless(strlen($key) === 16 && strlen($iv) === 16, RuntimeException::class, __('The session key and IV key must be exactly 16 characters each.'));

        return [$key, $iv];
    }

    private function base(Integration $integration): string
    {
        return self::URLS[$integration->setting('environment', 'production')] ?? self::URLS['production'];
    }

    private function cacheKey(Integration $integration): string
    {
        return 'integrations:golomt:'.(CustomerSchema::current()?->id ?? 0).':'.$integration->id.':'.sha1((string) $integration->setting('username').$integration->secret('password').$integration->secret('session_key'));
    }
}
