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
 * Khan Bank's Corporate Gateway, read only: accounts and statements. Built from an unofficial
 * description (the openlib-dev Go SDK, after Khan's CGW Developer Manual 1.1.7), not checked
 * against the bank yet: a token from the username and password the bank issues (HTTP Basic),
 * then GET calls with it.
 */
class KhanBank extends Provider implements BankProvider
{
    private const URLS = ['production' => 'https://api.khanbank.com', 'test' => 'https://doob.world:6442'];

    /** Statement lines per page, and pages read at most in one go. */
    private const PAGE = 100;

    private const MAX_PAGES = 100;

    public function key(): string
    {
        return 'khan_bank';
    }

    public function kind(): string
    {
        return 'bank';
    }

    public function label(): string
    {
        return 'Khan Bank';
    }

    public function description(): string
    {
        return 'Read your Khan Bank account statements every day through the bank’s Corporate Gateway.';
    }

    public function fields(): array
    {
        return [
            ['key' => 'environment', 'label' => 'Environment', 'type' => 'select', 'options' => ['production', 'test'], 'default' => 'production', 'help' => 'Test while the bank’s test access is set up, then production.'],
            ['key' => 'username', 'label' => 'User name', 'type' => 'text', 'required' => true, 'help' => 'Given by Khan Bank with the Corporate Gateway contract.'],
            ['key' => 'password', 'label' => 'Password', 'type' => 'secret', 'required' => true],
        ];
    }

    public function test(Integration $integration, ?string $to): string
    {
        Cache::forget($this->cacheKey($integration));
        $count = count($this->accounts($integration));

        return trans_choice('{0} Signed in, but no accounts came back.|{1} Signed in. Found 1 account.|[2,*] Signed in. Found :count accounts.', $count);
    }

    public function accounts(Integration $integration): array
    {
        $body = $this->get($integration, '/v1/accounts/')->json();
        $rows = is_array($body) ? ($body['accounts'] ?? (array_is_list($body) ? $body : [])) : [];

        return collect($rows)
            // Loan accounts have no statement to read.
            ->filter(fn ($a) => is_array($a) && ! empty($a['number']) && ($a['type'] ?? null) !== 'L')
            ->map(fn (array $a) => ['number' => (string) $a['number'], 'iban' => $a['ibanAcctNo'] ?? null, 'currency' => $a['currency'] ?? null, 'name' => $a['name'] ?? null])
            ->values()->all();
    }

    public function statement(Integration $integration, string $account, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $lines = [];
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $response = $this->get($integration, '/v1/statements/'.rawurlencode($account), [
                'from' => $from->format('Ymd'), 'to' => $to->format('Ymd'), 'page' => $page, 'size' => self::PAGE,
            ]);
            if ($response->status() === 204) {
                break;
            }
            $body = $response->json();
            $rows = is_array($body) ? ($body['transactions'] ?? []) : [];
            $currency = is_array($body) ? ($body['currency'] ?? null) : null;
            foreach ($rows as $row) {
                if (is_array($row) && isset($row['record'])) {
                    $lines[] = $this->line($row, $currency);
                }
            }
            if (count($rows) < self::PAGE) {
                break;
            }
        }

        return $lines;
    }

    /** One line: a credit has amount set and debit 0, a debit the other way round (no sign or flag). */
    private function line(array $row, ?string $currency): array
    {
        $debit = (float) ($row['debit'] ?? 0);
        $out = $debit > 0;

        return [
            'ref' => (string) $row['record'],
            'posted_at' => self::when($row['tranDate'] ?? $row['postDate'] ?? null, $row['time'] ?? null),
            'direction' => $out ? 'out' : 'in',
            'amount' => number_format(abs($out ? $debit : (float) ($row['amount'] ?? 0)), 2, '.', ''),
            'currency' => $currency,
            'balance' => isset($row['balance']) && is_numeric($row['balance']) ? number_format((float) $row['balance'], 2, '.', '') : null,
            'description' => $row['description'] ?? null,
            'counterparty_name' => null,
            'counterparty_account' => isset($row['relatedAccount']) && $row['relatedAccount'] !== '' ? (string) $row['relatedAccount'] : null,
            'raw' => $row,
        ];
    }

    /** A date in whatever shape it comes (20261216, 2026-12-16, 2026.12.16…) and an hhmmss… time. */
    public static function when(mixed $date, mixed $time = null): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $date);
        if (strlen($digits) < 8) {
            return null;
        }
        $clock = preg_replace('/\D/', '', (string) $time);
        $clock = strlen($clock) >= 6 ? substr($clock, 0, 2).':'.substr($clock, 2, 2).':'.substr($clock, 4, 2) : (strlen($digits) >= 14 ? substr($digits, 8, 2).':'.substr($digits, 10, 2).':'.substr($digits, 12, 2) : '00:00:00');

        return substr($digits, 0, 4).'-'.substr($digits, 4, 2).'-'.substr($digits, 6, 2).' '.$clock;
    }

    private function get(Integration $integration, string $path, array $query = [], bool $retried = false): Response
    {
        try {
            $response = Http::timeout(60)->acceptJson()->withoutRedirecting()->withToken($this->token($integration))->get($this->base($integration).$path, $query);
        } catch (ConnectionException) {
            throw new RuntimeException(__('Khan Bank could not be reached.'));
        }
        if ($response->status() === 401 && ! $retried) {
            Cache::forget($this->cacheKey($integration));

            return $this->get($integration, $path, $query, true);
        }
        if ($response->failed()) {
            throw new RuntimeException(self::error($response));
        }

        return $response;
    }

    private function token(Integration $integration): string
    {
        $cached = Cache::get($this->cacheKey($integration));
        if (is_string($cached)) {
            return $cached;
        }
        try {
            $response = Http::timeout(30)->acceptJson()->withoutRedirecting()
                ->withBasicAuth((string) $integration->setting('username'), (string) $integration->secret('password'))
                ->withBody('', 'application/x-www-form-urlencoded')
                ->post($this->base($integration).'/v1/auth/token?grant_type=client_credentials');
        } catch (ConnectionException) {
            throw new RuntimeException(__('Khan Bank could not be reached.'));
        }
        $token = $response->json('access_token');
        if ($response->failed() || ! is_string($token) || $token === '') {
            throw new RuntimeException($response->status() === 401 ? __('Khan Bank refused the user name or password.') : self::error($response));
        }
        $seconds = (int) ($response->json('access_token_expires_in') ?: 1799);
        Cache::put($this->cacheKey($integration), $token, now()->addSeconds(max(60, $seconds - 60)));

        return $token;
    }

    private function base(Integration $integration): string
    {
        return self::URLS[$integration->setting('environment', 'production')] ?? self::URLS['production'];
    }

    /** Ids repeat across company schemas, and the password can change: both are in the key. */
    private function cacheKey(Integration $integration): string
    {
        return 'integrations:khan:'.(CustomerSchema::current()?->id ?? 0).':'.$integration->id.':'.sha1((string) $integration->setting('username').$integration->secret('password'));
    }

    private static function error(Response $response): string
    {
        $message = $response->json('message') ?: Str::limit(trim(strip_tags($response->body())), 200);
        $hint = match ($response->status()) {
            403 => ' '.__('The contract may not include this service; ask the bank.'),
            429 => ' '.__('Too many requests; try again later.'),
            default => '',
        };

        return 'Khan Bank: '.($message !== '' ? $message : 'HTTP '.$response->status()).$hint;
    }
}
