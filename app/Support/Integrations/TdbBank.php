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
 * TDB's (Trade and Development Bank) Corporate Gateway, read only: accounts and statements.
 * Built from TDB's developer portal outline and an unofficial description (the openlib-dev Go
 * SDK, after CGW docs 2.0.1), not checked against the bank yet: an OAuth2 client-credentials
 * token (JSON body, about 5 minutes), then GET calls with it. A statement covers at most three
 * months, so longer ranges are read in parts.
 */
class TdbBank extends Provider implements BankProvider
{
    private const URLS = ['production' => 'https://api.tdbm.mn', 'test' => 'https://api-sandbox.tdbmlabs.mn:8443'];

    /** The bank refuses ranges over three months. */
    private const MAX_DAYS = 90;

    public function key(): string
    {
        return 'tdb_bank';
    }

    public function kind(): string
    {
        return 'bank';
    }

    public function label(): string
    {
        return 'TDB (Trade and Development Bank)';
    }

    public function description(): string
    {
        return 'Read your TDB account statements every day through the bank’s Corporate Gateway.';
    }

    public function fields(): array
    {
        return [
            ['key' => 'environment', 'label' => 'Environment', 'type' => 'select', 'options' => ['production', 'test'], 'default' => 'production', 'help' => 'Each environment has its own client ID and secret, from onboard.tdbm.mn.'],
            ['key' => 'client_id', 'label' => 'Client ID', 'type' => 'text', 'required' => true],
            ['key' => 'client_secret', 'label' => 'Client secret', 'type' => 'secret', 'required' => true],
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
        $rows = $this->get($integration, '/accounts')->json('data');

        return collect(is_array($rows) ? $rows : [])
            ->filter(fn ($a) => is_array($a) && ! empty($a['ACNTNO']))
            ->map(fn (array $a) => ['number' => (string) $a['ACNTNO'], 'iban' => $a['IBAN'] ?? null, 'currency' => $a['CURCODE'] ?? null, 'name' => $a['ACNTNAME'] ?? null])
            ->values()->all();
    }

    public function statement(Integration $integration, string $account, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $lines = [];
        for ($start = $from; $start->lte($to); $start = $end->addDay()) {
            $end = $start->addDays(self::MAX_DAYS - 1)->min($to);
            $body = $this->get($integration, '/accounts/statement/'.rawurlencode($account), [
                'from' => $start->format('Y/m/d'), 'to' => $end->format('Y/m/d'), 'page' => 1, 'size' => 100000,
            ])->json();
            foreach (is_array($body) ? ($body['txn'] ?? []) : [] as $row) {
                if (is_array($row)) {
                    $lines[] = $this->line($row);
                }
            }
        }

        return $lines;
    }

    /** One line: credit is money in; debit (sent negative) is money out. */
    private function line(array $row): array
    {
        $credit = abs((float) ($row['credit'] ?? 0));
        $debit = abs((float) ($row['debit'] ?? 0));
        $out = $debit > 0 && $credit == 0;

        return [
            // refno is the bank's own reference; without one, the line's content stands in for it.
            'ref' => (string) ($row['refno'] ?? '') !== '' ? (string) $row['refno'] : 'h:'.sha1(json_encode($row)),
            'posted_at' => KhanBank::when($row['txndate'] ?? null),
            'direction' => $out ? 'out' : 'in',
            'amount' => number_format($out ? $debit : $credit, 2, '.', ''),
            'currency' => null,
            'balance' => isset($row['balance']) && is_numeric($row['balance']) ? number_format((float) $row['balance'], 2, '.', '') : null,
            'description' => $row['txndesc'] ?? null,
            'counterparty_name' => $row['contacntname'] ?? null,
            'counterparty_account' => isset($row['contacntno']) && $row['contacntno'] !== '' ? (string) $row['contacntno'] : null,
            'raw' => $row,
        ];
    }

    private function get(Integration $integration, string $path, array $query = [], bool $retried = false): Response
    {
        try {
            $response = Http::timeout(60)->acceptJson()->withoutRedirecting()->withToken($this->token($integration))->get($this->base($integration).$path, $query);
        } catch (ConnectionException) {
            throw new RuntimeException(__('TDB could not be reached.'));
        }
        if ($response->status() === 401 && ! $retried) {
            Cache::forget($this->cacheKey($integration));

            return $this->get($integration, $path, $query, true);
        }
        // A 200 can still be a refusal: {"success": false, "message": …}.
        if ($response->failed() || $response->json('success') === false) {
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
            $response = Http::timeout(30)->acceptJson()->asJson()->withoutRedirecting()->post($this->base($integration).'/oauth2/token', [
                'grant_type' => 'client_credentials',
                'client_id' => (string) $integration->setting('client_id'),
                'client_secret' => (string) $integration->secret('client_secret'),
            ]);
        } catch (ConnectionException) {
            throw new RuntimeException(__('TDB could not be reached.'));
        }
        $token = $response->json('token') ?? $response->json('data.token');
        if ($response->failed() || ! is_string($token) || $token === '') {
            throw new RuntimeException(in_array($response->status(), [400, 401], true) ? __('TDB refused the client ID or secret.').' '.self::error($response) : self::error($response));
        }
        Cache::put($this->cacheKey($integration), $token, now()->addSeconds(max(30, self::expiresIn($token) - 30)));

        return $token;
    }

    /** Seconds left on the token, from its JWT exp claim; 5 minutes when it has none. */
    private static function expiresIn(string $jwt): int
    {
        $payload = json_decode((string) base64_decode(strtr(explode('.', $jwt)[1] ?? '', '-_', '+/'), false), true);
        $exp = is_array($payload) ? (int) ($payload['exp'] ?? 0) : 0;

        return $exp > time() ? min($exp - time(), 3600) : 300;
    }

    private function base(Integration $integration): string
    {
        return self::URLS[$integration->setting('environment', 'production')] ?? self::URLS['production'];
    }

    private function cacheKey(Integration $integration): string
    {
        return 'integrations:tdb:'.(CustomerSchema::current()?->id ?? 0).':'.$integration->id.':'.sha1((string) $integration->setting('client_id').$integration->secret('client_secret').$integration->setting('environment'));
    }

    private static function error(Response $response): string
    {
        $message = $response->json('message') ?? $response->json('msg') ?? $response->json('error');
        $message = is_string($message) && $message !== '' ? $message : Str::limit(trim(strip_tags($response->body())), 200);
        $hint = $response->status() === 403 ? ' '.__('The contract may not include this service; ask the bank.') : '';

        return 'TDB: '.($message !== '' ? $message : 'HTTP '.$response->status()).$hint;
    }
}
