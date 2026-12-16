<?php

namespace App\Support\Integrations;

use App\Models\Integration;
use App\Support\CustomerSchema;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * MonPay invoices (Mobicom's wallet): the customer opens MonPay's page for the invoice (a QR to
 * scan on a computer, a link on a phone) and pays in the MonPay app. OAuth client credentials of
 * the company's MonPay merchant app; invoices go to its branch (receiver). Shapes follow the
 * open-source techpartners-asia/monpay-go client; MonPay's docs (developers.monpay.mn) are an app
 * that could not be read.
 */
class MonPay extends Provider implements PaymentProvider
{
    public function key(): string
    {
        return 'monpay';
    }

    public function kind(): string
    {
        return 'payment';
    }

    public function label(): string
    {
        return 'MonPay';
    }

    public function description(): string
    {
        return 'Take payments on record forms in the MonPay app; the record is marked paid.';
    }

    public function fields(): array
    {
        return [
            ['key' => 'url', 'label' => 'Address', 'type' => 'text', 'default' => 'https://z-wallet.monpay.mn/v2'],
            ['key' => 'client_id', 'label' => 'Client ID', 'type' => 'text', 'required' => true, 'help' => 'From MonPay when your merchant app is registered.'],
            ['key' => 'client_secret', 'label' => 'Client secret', 'type' => 'secret', 'required' => true],
            ['key' => 'receiver', 'label' => 'Branch username', 'type' => 'text', 'required' => true, 'help' => 'The MonPay branch the money goes to.'],
            ['key' => 'redirect_uri', 'label' => 'Return address', 'type' => 'text', 'required' => true, 'help' => 'Where MonPay sends the customer after paying; must be the one registered with MonPay.'],
        ];
    }

    public function check(array $settings, array $secrets): array
    {
        $errors = [];
        $settings['url'] = rtrim(trim((string) ($settings['url'] ?? '')), '/') ?: 'https://z-wallet.monpay.mn/v2';
        foreach (['url', 'redirect_uri'] as $key) {
            if (! str_starts_with((string) ($settings[$key] ?? ''), 'https://')) {
                $errors["settings.{$key}"] = __('The address must start with https://.');
            }
        }

        return [$settings, $errors];
    }

    public function test(Integration $integration, ?string $to): string
    {
        Cache::forget($this->cacheKey($integration));
        $this->token($integration);

        return __('Signed in to MonPay.');
    }

    public function createInvoice(Integration $integration, array $invoice): array
    {
        $result = $this->result($this->send($integration, fn ($http) => $http->post('/api/oauth/invoice', [
            'redirectUri' => (string) $integration->setting('redirect_uri'),
            'amount' => (float) $invoice['amount'],
            'clientServiceUrl' => $invoice['callback_url'],
            'receiver' => (string) $integration->setting('receiver'),
            'invoiceType' => 'P2B',
            'description' => Str::limit($invoice['description'], 250, ''),
        ])));
        $id = (string) ($result['id'] ?? '');
        throw_if($id === '', RuntimeException::class, __('MonPay did not open the invoice.'));
        $page = rtrim((string) $integration->setting('url'), '/').'/invoice/'.rawurlencode($id);

        return ['invoice_id' => $id, 'qr_text' => $page, 'qr_image' => null, 'pay_url' => $page, 'app_links' => []];
    }

    public function paymentStatus(Integration $integration, string $invoiceId): array
    {
        $result = $this->result($this->send($integration, fn ($http) => $http->get('/api/oauth/invoice/'.rawurlencode($invoiceId))));
        $paid = strtoupper((string) ($result['status'] ?? '')) === 'PAID';

        return ['paid_amount' => $paid ? number_format((float) ($result['amount'] ?? 0), 2, '.', '') : '0.00', 'payment_id' => $paid ? (string) ($result['txnId'] ?? $invoiceId) : null];
    }

    public function cancel(Integration $integration, string $invoiceId): void
    {
        try {
            $this->send($integration, fn ($http) => $http->get('/api/oauth/invoice/cancel', ['invoiceId' => $invoiceId]));
        } catch (Throwable) {
            // An invoice that can't be cancelled just stays unpaid.
        }
    }

    /** MonPay answers 200 with intCode other than 0 when it refuses. */
    private function result(Response $response): array
    {
        $intCode = $response->json('intCode');
        throw_if($intCode !== null && (int) $intCode !== 0, RuntimeException::class, 'MonPay: '.Str::limit((string) ($response->json('info') ?? $response->json('code')), 300));

        return (array) ($response->json('result') ?? []);
    }

    private function send(Integration $integration, callable $call, bool $retried = false): Response
    {
        try {
            $response = $call(Http::baseUrl((string) $integration->setting('url'))->acceptJson()->asJson()->timeout(20)->withoutRedirecting()->withToken($this->token($integration)));
        } catch (ConnectionException) {
            throw new RuntimeException(__('MonPay could not be reached.'));
        }
        if ($response->status() === 401 && ! $retried) {
            Cache::forget($this->cacheKey($integration));

            return $this->send($integration, $call, true);
        }
        throw_if($response->failed(), RuntimeException::class, 'MonPay: '.Str::limit((string) ($response->json('info') ?? $response->json('message') ?? 'HTTP '.$response->status()), 300));

        return $response;
    }

    private function token(Integration $integration): string
    {
        $cached = Cache::get($this->cacheKey($integration));
        if (is_string($cached)) {
            return $cached;
        }
        try {
            $response = Http::asForm()->acceptJson()->timeout(20)->withoutRedirecting()->post(rtrim((string) $integration->setting('url'), '/').'/oauth/token', [
                'client_id' => (string) $integration->setting('client_id'), 'client_secret' => (string) $integration->secret('client_secret'), 'grant_type' => 'client_credentials',
            ]);
        } catch (ConnectionException) {
            throw new RuntimeException(__('MonPay could not be reached.'));
        }
        $token = $response->json('access_token');
        throw_if($response->failed() || ! is_string($token) || $token === '', RuntimeException::class, __('MonPay refused the client ID or secret.'));
        // Without expires_in, 30 minutes (what MonPay's clients assume).
        Cache::put($this->cacheKey($integration), $token, now()->addSeconds(max(60, (int) $response->json('expires_in', 1800) - 60)));

        return $token;
    }

    private function cacheKey(Integration $integration): string
    {
        return 'integrations:monpay:'.(CustomerSchema::current()?->id ?? 0).':'.$integration->id.':'.sha1((string) $integration->setting('client_id').$integration->secret('client_secret').$integration->setting('url'));
    }
}
