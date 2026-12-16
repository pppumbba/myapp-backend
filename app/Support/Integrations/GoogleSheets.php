<?php

namespace App\Support\Integrations;

use App\Models\Integration;
use App\Support\CustomerSchema;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Google Sheets through the company's own Google Cloud service account: its JSON key is pasted in
 * (kept encrypted), and each spreadsheet is shared with the account's email as an editor. No Google
 * review is needed, and one company's account never reaches another's sheets. Values are written
 * RAW, so text from records is never read as a formula.
 */
class GoogleSheets extends Provider
{
    private const SCOPE = 'https://www.googleapis.com/auth/spreadsheets';

    private const API = 'https://sheets.googleapis.com/v4/spreadsheets/';

    public function key(): string
    {
        return 'google_sheets';
    }

    public function kind(): string
    {
        return 'sheets';
    }

    public function label(): string
    {
        return 'Google Sheets';
    }

    public function description(): string
    {
        return 'Send grids to Google Sheets, by hand or every hour or day, through your own Google service account.';
    }

    public function fields(): array
    {
        return [
            ['key' => 'service_account', 'label' => 'Service account key (JSON)', 'type' => 'secret', 'required' => true, 'placeholder' => '{"type": "service_account", …}',
                'help' => 'In Google Cloud: turn on the Google Sheets API, make a service account, add a JSON key and paste the whole file here. Then share each spreadsheet with the account’s email as an editor.'],
        ];
    }

    public function check(array $settings, array $secrets): array
    {
        $key = json_decode((string) ($secrets['service_account'] ?? ''), true);
        if (! is_array($key) || ($key['type'] ?? null) !== 'service_account' || empty($key['client_email']) || empty($key['private_key'])) {
            return [$settings, ['secrets.service_account' => __('Paste the whole JSON key file of a service account.')]];
        }
        if (openssl_pkey_get_private($key['private_key']) === false) {
            return [$settings, ['secrets.service_account' => __('The private key in that file can’t be read.')]];
        }

        return [[...$settings, 'client_email' => $key['client_email']], []];
    }

    public function testTo(): ?array
    {
        return ['label' => 'Spreadsheet', 'placeholder' => 'Link of a spreadsheet shared with the service account (optional)'];
    }

    public function test(Integration $integration, ?string $to): string
    {
        $this->token($integration, fresh: true);
        $email = (string) $integration->setting('client_email');
        if ($to === null || trim($to) === '') {
            return __('Google accepted the key. Share your spreadsheets with :email as an editor.', ['email' => $email]);
        }
        $sheet = self::spreadsheetId($to);
        throw_unless($sheet, RuntimeException::class, __('That is not a Google Sheets link.'));
        $title = $this->call($integration, fn (PendingRequest $http) => $http->get(self::API.$sheet, ['fields' => 'properties.title']))->json('properties.title');

        return __('It can open “:title”. Grids can be sent to it.', ['title' => $title]);
    }

    /** The spreadsheet id in a link (…/spreadsheets/d/{id}/…) or the id itself; null when neither. */
    public static function spreadsheetId(string $linkOrId): ?string
    {
        $value = trim($linkOrId);
        if (preg_match('~/spreadsheets/d/([A-Za-z0-9_-]{20,})~', $value, $m)) {
            return $m[1];
        }

        return preg_match('~^[A-Za-z0-9_-]{20,}$~', $value) ? $value : null;
    }

    /**
     * Writes rows into a tab, making the tab when it is missing. replace clears the tab and writes
     * the headers and rows; append adds the rows below, with the headers first on an empty tab.
     *
     * @param  list<string>  $headers
     * @param  iterable<list<mixed>>  $rows
     */
    public function write(Integration $integration, string $spreadsheetId, string $tab, array $headers, iterable $rows, bool $append): void
    {
        $values = collect($rows)->map(fn (array $row) => array_map(fn ($v) => $v ?? '', $row))->values()->all();
        $range = rawurlencode("'".str_replace("'", "''", $tab)."'");
        $base = self::API.$spreadsheetId;

        $tabs = $this->call($integration, fn (PendingRequest $http) => $http->get($base, ['fields' => 'sheets.properties.title']))->json('sheets.*.properties.title') ?? [];
        if (! in_array($tab, $tabs, true)) {
            $this->call($integration, fn (PendingRequest $http) => $http->post("{$base}:batchUpdate", ['requests' => [['addSheet' => ['properties' => ['title' => $tab]]]]]));
        }

        if ($append) {
            $empty = $this->call($integration, fn (PendingRequest $http) => $http->get("{$base}/values/{$range}!A1:A1"))->json('values') === null;
            if ($empty) {
                array_unshift($values, $headers);
            }
            if ($values !== []) {
                $this->call($integration, fn (PendingRequest $http) => $http->post("{$base}/values/{$range}!A1:append?valueInputOption=RAW&insertDataOption=INSERT_ROWS", ['values' => $values]));
            }

            return;
        }

        $this->call($integration, fn (PendingRequest $http) => $http->post("{$base}/values/{$range}:clear"));
        $this->call($integration, fn (PendingRequest $http) => $http->put("{$base}/values/{$range}!A1?valueInputOption=RAW", ['values' => [$headers, ...$values]]));
    }

    /** One Sheets API call with the account's token; Google's own message when it fails. */
    private function call(Integration $integration, callable $request): Response
    {
        try {
            $response = $request(Http::timeout(30)->withToken($this->token($integration))->acceptJson());
        } catch (ConnectionException) {
            throw new RuntimeException(__('Google could not be reached.'));
        }
        if ($response->failed()) {
            $message = $response->json('error.message') ?: (string) $response->status();
            if ($response->status() === 403 || $response->status() === 404) {
                $message .= ' '.__('Is the spreadsheet shared with :email as an editor?', ['email' => $integration->setting('client_email')]);
            }
            throw new RuntimeException('Google Sheets: '.Str::limit($message, 300));
        }

        return $response;
    }

    /** An access token for the service account (a signed JWT traded at Google), kept for 50 minutes. */
    private function token(Integration $integration, bool $fresh = false): string
    {
        $key = json_decode((string) $integration->secret('service_account'), true);
        throw_unless(is_array($key) && ! empty($key['client_email']) && ! empty($key['private_key']), RuntimeException::class, __('Paste the whole JSON key file of a service account.'));
        // Ids repeat across company schemas, and the key file can be replaced: both are in the cache key.
        $cacheKey = 'integrations:google:'.(CustomerSchema::current()?->id ?? 0).':'.$integration->id.':'.sha1($key['private_key_id'] ?? $key['client_email']);
        if ($fresh) {
            Cache::forget($cacheKey);
        }

        return Cache::remember($cacheKey, now()->addMinutes(50), function () use ($key) {
            $tokenUri = 'https://oauth2.googleapis.com/token';
            $now = time();
            $part = fn (array $data) => rtrim(strtr(base64_encode(json_encode($data)), '+/', '-_'), '=');
            $unsigned = $part(['alg' => 'RS256', 'typ' => 'JWT']).'.'.$part(['iss' => $key['client_email'], 'scope' => self::SCOPE, 'aud' => $tokenUri, 'iat' => $now, 'exp' => $now + 3600]);
            throw_unless(openssl_sign($unsigned, $signature, $key['private_key'], OPENSSL_ALGO_SHA256), RuntimeException::class, __('The private key in that file can’t be read.'));
            try {
                $response = Http::timeout(15)->asForm()->post($tokenUri, [
                    'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                    'assertion' => $unsigned.'.'.rtrim(strtr(base64_encode($signature), '+/', '-_'), '='),
                ]);
            } catch (ConnectionException) {
                throw new RuntimeException(__('Google could not be reached.'));
            }
            throw_unless($response->successful() && $response->json('access_token'), RuntimeException::class,
                'Google: '.($response->json('error_description') ?: $response->json('error') ?: $response->status()));

            return $response->json('access_token');
        });
    }
}
