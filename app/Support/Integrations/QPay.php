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
use Throwable;

/**
 * QPay merchant API v2, with the company's own merchant account: invoices paid by scanning a QR
 * or opening a bank's app, and a payment check by invoice. Money goes to the company's account.
 */
class QPay extends Provider implements PaymentProvider
{
    private const URLS = ['production' => 'https://merchant.qpay.mn', 'test' => 'https://merchant-sandbox.qpay.mn'];

    public function key(): string
    {
        return 'qpay';
    }

    public function kind(): string
    {
        return 'payment';
    }

    public function label(): string
    {
        return 'QPay';
    }

    public function description(): string
    {
        return 'Take payments on record forms: customers scan a QR or open their bank’s app, and the record is marked paid.';
    }

    public function fields(): array
    {
        return [
            ['key' => 'environment', 'label' => 'Environment', 'type' => 'select', 'options' => ['production', 'test'], 'default' => 'production', 'help' => 'Test uses QPay’s sandbox; no real money moves.'],
            ['key' => 'client_id', 'label' => 'Client ID', 'type' => 'text', 'required' => true, 'help' => 'From your QPay merchant contract.'],
            ['key' => 'client_secret', 'label' => 'Client secret', 'type' => 'secret', 'required' => true],
            ['key' => 'invoice_code', 'label' => 'Invoice code', 'type' => 'text', 'required' => true, 'help' => 'Given by QPay, e.g. YOUR_COMPANY_INVOICE.'],
        ];
    }

    public function test(Integration $integration, ?string $to): string
    {
        Cache::forget($this->cacheKey($integration));
        $this->token($integration);

        return __('Signed in to QPay.');
    }

    public function createInvoice(Integration $integration, array $invoice): array
    {
        $response = $this->send(fn (PendingRequest $http) => $http->post('/v2/invoice', [
            'invoice_code' => (string) $integration->setting('invoice_code'),
            'sender_invoice_no' => $invoice['reference'],
            'invoice_receiver_code' => 'terminal',
            'invoice_description' => Str::limit($invoice['description'], 250, ''),
            'amount' => (float) $invoice['amount'],
            'callback_url' => $invoice['callback_url'],
        ]), $integration);
        $id = $response->json('invoice_id');
        throw_unless(is_string($id) && $id !== '', RuntimeException::class, __('QPay did not open the invoice.'));
        $image = $response->json('qr_image');

        return [
            'invoice_id' => $id,
            'qr_text' => $response->json('qr_text'),
            'qr_image' => is_string($image) && $image !== '' ? 'data:image/png;base64,'.$image : null,
            'pay_url' => $response->json('qPay_shortUrl'),
            'app_links' => collect($response->json('urls') ?? [])
                ->filter(fn ($u) => is_array($u) && is_string($u['link'] ?? null) && preg_match('/^[a-z][a-z0-9+.-]*:/i', $u['link']) && ! preg_match('/^(javascript|data|vbscript):/i', $u['link']))
                ->map(fn (array $u) => ['name' => (string) ($u['description'] ?? $u['name'] ?? ''), 'logo' => is_string($u['logo'] ?? null) && str_starts_with($u['logo'], 'https://') ? $u['logo'] : null, 'link' => $u['link']])
                ->values()->all(),
        ];
    }

    public function paymentStatus(Integration $integration, string $invoiceId): array
    {
        $response = $this->send(fn (PendingRequest $http) => $http->post('/v2/payment/check', [
            'object_type' => 'INVOICE',
            'object_id' => $invoiceId,
            'offset' => ['page_number' => 1, 'page_limit' => 100],
        ]), $integration);
        $paid = collect($response->json('rows') ?? [])->filter(fn ($r) => is_array($r) && strtoupper((string) ($r['payment_status'] ?? '')) === 'PAID');

        return [
            'paid_amount' => number_format((float) ($response->json('paid_amount') ?? $paid->sum(fn ($r) => (float) ($r['payment_amount'] ?? 0))), 2, '.', ''),
            'payment_id' => $paid->isNotEmpty() ? (string) $paid->first()['payment_id'] : null,
        ];
    }

    public function cancel(Integration $integration, string $invoiceId): void
    {
        try {
            $this->send(fn (PendingRequest $http) => $http->delete('/v2/invoice/'.rawurlencode($invoiceId)), $integration);
        } catch (Throwable) {
            // An invoice that can't be cancelled just expires.
        }
    }

    /** @param  callable(PendingRequest): Response  $call */
    private function send(callable $call, Integration $integration, bool $retried = false): Response
    {
        try {
            $response = $call(Http::baseUrl($this->base($integration))->acceptJson()->asJson()->timeout(20)->withoutRedirecting()->withToken($this->token($integration)));
        } catch (ConnectionException) {
            throw new RuntimeException(__('QPay could not be reached.'));
        }
        if ($response->status() === 401 && ! $retried) {
            Cache::forget($this->cacheKey($integration));

            return $this->send($call, $integration, true);
        }
        if ($response->failed()) {
            $message = $response->json('message') ?? $response->json('error');
            throw new RuntimeException('QPay: '.(is_string($message) && $message !== '' ? $message : 'HTTP '.$response->status()));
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
            $response = Http::baseUrl($this->base($integration))->acceptJson()->timeout(20)->withoutRedirecting()
                ->withBasicAuth((string) $integration->setting('client_id'), (string) $integration->secret('client_secret'))
                ->post('/v2/auth/token');
        } catch (ConnectionException) {
            throw new RuntimeException(__('QPay could not be reached.'));
        }
        $token = $response->json('access_token');
        if ($response->failed() || ! is_string($token) || $token === '') {
            throw new RuntimeException(__('QPay refused the client ID or secret.'));
        }
        // expires_in has been seen as a Unix time rather than a number of seconds: both are read.
        $expires = (int) $response->json('expires_in', 3600);
        $seconds = $expires > 1_000_000_000 ? $expires - time() : $expires;
        Cache::put($this->cacheKey($integration), $token, now()->addSeconds(min(86400, max(60, $seconds - 60))));

        return $token;
    }

    private function base(Integration $integration): string
    {
        return self::URLS[$integration->setting('environment', 'production')] ?? self::URLS['production'];
    }

    private function cacheKey(Integration $integration): string
    {
        return 'integrations:qpay:'.(CustomerSchema::current()?->id ?? 0).':'.$integration->id.':'.sha1((string) $integration->setting('client_id').$integration->secret('client_secret').$integration->setting('environment'));
    }
}
