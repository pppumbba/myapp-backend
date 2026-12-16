<?php

namespace App\Support\Integrations;

use App\Models\Integration;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * E-barimt (Mongolia's electronic VAT receipts) through the company's own PosAPI 3.0: the tax
 * office's program the company runs and registers (operator + merchant approval), which issues
 * receipts and forwards them to ebarimt.mn. PosAPI has no password of its own, so it must stay
 * private: on the company's network, or behind a proxy that wants the token kept here.
 * Register numbers are turned into a company's TIN with ebarimt's public lookup.
 */
class EBarimt extends Provider
{
    /** Ebarimt's public lookups (a register number's TIN, a TIN's name). */
    private const LOOKUP = ['production' => 'https://api.ebarimt.mn', 'staging' => 'https://st-api.ebarimt.mn'];

    public function key(): string
    {
        return 'ebarimt';
    }

    public function kind(): string
    {
        return 'receipt';
    }

    public function label(): string
    {
        return 'E-barimt';
    }

    public function description(): string
    {
        return 'Issue e-barimt VAT receipts from record forms through your own PosAPI.';
    }

    public function fields(): array
    {
        return [
            ['key' => 'url', 'label' => 'PosAPI address', 'type' => 'text', 'required' => true, 'help' => 'Where your PosAPI 3.0 answers, e.g. http://192.168.1.20:7080. Never open it to the internet without a proxy that checks a token.'],
            ['key' => 'token', 'label' => 'Proxy token', 'type' => 'secret', 'help' => 'Only when PosAPI sits behind a proxy: sent as a Bearer token.'],
            ['key' => 'merchant_tin', 'label' => 'Merchant TIN', 'type' => 'text', 'required' => true, 'help' => 'Your company’s taxpayer number (ТТД), 11 or 14 digits.'],
            ['key' => 'district_code', 'label' => 'District code', 'type' => 'text', 'required' => true, 'help' => 'The 4-digit code of the district where you sell, e.g. 3505.'],
            ['key' => 'environment', 'label' => 'Environment', 'type' => 'select', 'options' => ['production', 'staging'], 'default' => 'production', 'help' => 'Staging when your PosAPI is the tax office’s test build.'],
        ];
    }

    public function check(array $settings, array $secrets): array
    {
        $errors = [];
        if ($problem = OpenAiCompatible::urlProblem((string) ($settings['url'] ?? ''), allowPrivate: true)) {
            $errors['settings.url'] = $problem;
        }
        $tin = preg_replace('/\s+/', '', (string) ($settings['merchant_tin'] ?? ''));
        if (! preg_match('/^(\d{11}|\d{14})$/', $tin)) {
            $errors['settings.merchant_tin'] = __('The merchant TIN has 11 or 14 digits.');
        }
        $district = trim((string) ($settings['district_code'] ?? ''));
        if (! preg_match('/^\d{4}$/', $district)) {
            $errors['settings.district_code'] = __('The district code has 4 digits.');
        }

        return [[...$settings, 'url' => rtrim(trim((string) ($settings['url'] ?? '')), '/'), 'merchant_tin' => $tin, 'district_code' => $district], $errors];
    }

    public function test(Integration $integration, ?string $to): string
    {
        $info = $this->info($integration);
        $tin = (string) $integration->setting('merchant_tin');
        // PosAPI lists the merchants that approved it; the company must be one of them.
        throw_unless(str_contains(json_encode($info['merchants'] ?? $info) ?: '', $tin), RuntimeException::class, __('PosAPI is running, but merchant :tin has not approved it yet. Approve the PosAPI request in your ebarimt account.', ['tin' => $tin]));

        return __('PosAPI is running (POS :pos) and can issue receipts for :tin.', ['pos' => $info['posNo'] ?? '?', 'tin' => $tin]);
    }

    /** @return array<string, mixed> PosAPI's own information: operator, posNo, merchants, lastSentDate… */
    public function info(Integration $integration): array
    {
        $response = $this->send($integration, fn (PendingRequest $http) => $http->get('/rest/info'));
        $info = $response->json();
        throw_unless(is_array($info), RuntimeException::class, __('PosAPI did not answer as expected.'));

        return $info;
    }

    /**
     * Issues a receipt (POST /rest/receipt). Amounts include every tax.
     *
     * @param  array<string, mixed>  $receipt
     * @return array{id: string, lottery: ?string, qrData: ?string, date: ?string, easy: ?bool, raw: array}
     */
    public function issue(Integration $integration, array $receipt): array
    {
        $receipt += ['merchantTin' => (string) $integration->setting('merchant_tin'), 'districtCode' => (string) $integration->setting('district_code')];
        if (empty($receipt['posNo']) && ($pos = $this->info($integration)['posNo'] ?? null)) {
            $receipt['posNo'] = (string) $pos;
        }
        foreach ($receipt['receipts'] ?? [] as $i => $sub) {
            $receipt['receipts'][$i]['merchantTin'] ??= $receipt['merchantTin'];
        }
        $response = $this->send($integration, fn (PendingRequest $http) => $http->post('/rest/receipt', $receipt));
        $body = $response->json() ?? [];
        $id = (string) ($body['id'] ?? '');
        throw_unless(($body['status'] ?? null) === 'SUCCESS' && $id !== '', RuntimeException::class, __('E-barimt refused the receipt: :message', ['message' => $body['message'] ?? $body['status'] ?? __('no answer')]));

        return ['id' => $id, 'lottery' => $body['lottery'] ?? null, 'qrData' => $body['qrData'] ?? null, 'date' => $body['date'] ?? null, 'easy' => $body['easy'] ?? null, 'raw' => $body];
    }

    /** Returns (cancels) a receipt: DELETE /rest/receipt with its id and the date it was issued. */
    public function returnReceipt(Integration $integration, string $id, string $date): void
    {
        $response = $this->send($integration, fn (PendingRequest $http) => $http->send('DELETE', '/rest/receipt', ['json' => ['id' => $id, 'date' => $date]]), allowEmpty: true);
        $status = $response->json('status');
        throw_if(is_string($status) && $status !== 'SUCCESS', RuntimeException::class, __('E-barimt refused the return: :message', ['message' => $response->json('message') ?? $status]));
    }

    /** Sends PosAPI's waiting receipts to ebarimt.mn now (it also does so by itself). */
    public function sendData(Integration $integration): void
    {
        $this->send($integration, function (PendingRequest $http) {
            $response = $http->get('/rest/sendData');

            // The tax office's guide names it /rest/send; PosAPI 3 builds answer /rest/sendData.
            return $response->status() === 404 ? $http->get('/rest/send') : $response;
        }, allowEmpty: true);
    }

    /**
     * A company's TIN and name from its register number (or a TIN as it is), with ebarimt's
     * public lookup. Null when nobody has that number.
     *
     * @return array{tin: string, name: ?string, vat_payer: ?bool}|null
     */
    public function customer(Integration $integration, string $number): ?array
    {
        $number = mb_strtoupper(preg_replace('/\s+/', '', $number));
        $base = self::LOOKUP[$integration->setting('environment')] ?? self::LOOKUP['production'];
        try {
            $tin = preg_match('/^(\d{11}|\d{14})$/', $number) ? $number : null;
            if (! $tin) {
                $found = Http::timeout(15)->acceptJson()->get($base.'/api/info/check/getTinInfo', ['regNo' => $number]);
                $data = $found->json('data');
                if (! $found->successful() || $data === null || $data === '') {
                    return null;
                }
                $tin = (string) $data;
            }
            $info = Http::timeout(15)->acceptJson()->get($base.'/api/info/check/getInfo', ['tin' => $tin])->json('data');
        } catch (ConnectionException) {
            throw new RuntimeException(__('Ebarimt’s lookup could not be reached.'));
        }
        if (is_array($info) && array_key_exists('found', $info) && ! $info['found']) {
            return null;
        }

        return ['tin' => $tin, 'name' => is_array($info) ? ($info['name'] ?? null) : null, 'vat_payer' => is_array($info) ? ($info['vatPayer'] ?? null) : null];
    }

    /** @param  callable(PendingRequest): Response  $call */
    private function send(Integration $integration, callable $call, bool $allowEmpty = false): Response
    {
        $http = Http::baseUrl(rtrim((string) $integration->setting('url'), '/'))->timeout(30)->acceptJson()->asJson()->withoutRedirecting();
        if ($token = $integration->secret('token')) {
            $http = $http->withToken($token);
        }
        try {
            $response = $call($http);
        } catch (ConnectionException) {
            throw new RuntimeException(__('PosAPI could not be reached at :url.', ['url' => $integration->setting('url')]));
        }
        if ($response->status() === 503) {
            throw new RuntimeException(__('PosAPI is not set up yet: open its page (/web) and choose the operator.'));
        }
        if ($response->failed()) {
            throw new RuntimeException(__('PosAPI answered :status: :message', ['status' => $response->status(), 'message' => mb_substr((string) ($response->json('message') ?? $response->body()), 0, 300)]));
        }
        throw_if(! $allowEmpty && $response->json() === null, RuntimeException::class, __('PosAPI did not answer as expected.'));

        return $response;
    }
}
