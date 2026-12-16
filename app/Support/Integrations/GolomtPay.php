<?php

namespace App\Support\Integrations;

use App\Models\Integration;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Golomt Bank's e-commerce gateway: an invoice the customer pays on Golomt's page by card, or
 * in SocialPay (Golomt's app). Requests carry the merchant's bearer token and an HMAC-SHA256
 * checksum with the merchant's secret; answers are checked the same way. Shapes follow the
 * open-source techpartners-asia/golomt-api-go client, not Golomt's own (unpublished) spec.
 */
class GolomtPay extends Provider implements PaymentProvider
{
    public function key(): string
    {
        return 'golomt_pay';
    }

    public function kind(): string
    {
        return 'payment';
    }

    public function label(): string
    {
        return 'Golomt e-commerce (card, SocialPay)';
    }

    public function description(): string
    {
        return 'Take payments on record forms by card on Golomt Bank’s page, or in SocialPay; the record is marked paid.';
    }

    public function fields(): array
    {
        return [
            ['key' => 'url', 'label' => 'Address', 'type' => 'text', 'default' => 'https://ecommerce.golomtbank.com', 'help' => 'From your Golomt e-commerce contract; Golomt gives a separate test address.'],
            ['key' => 'token', 'label' => 'Bearer token', 'type' => 'secret', 'required' => true],
            ['key' => 'secret', 'label' => 'Secret key', 'type' => 'secret', 'required' => true, 'help' => 'Signs each request (HMAC-SHA256).'],
            ['key' => 'language', 'label' => 'Payment page language', 'type' => 'select', 'options' => ['MN', 'EN'], 'default' => 'MN'],
        ];
    }

    public function check(array $settings, array $secrets): array
    {
        $settings['url'] = rtrim(trim((string) ($settings['url'] ?? '')), '/') ?: 'https://ecommerce.golomtbank.com';

        return [$settings, str_starts_with($settings['url'], 'https://') ? [] : ['settings.url' => __('The address must start with https://.')]];
    }

    /** Asks about a transaction that doesn't exist: a refused token is the only failure. */
    public function test(Integration $integration, ?string $to): string
    {
        $tx = 'test'.Str::random(12);
        $this->post($integration, '/api/inquiry', ['checksum' => $this->sign($integration, $tx.$tx), 'transactionId' => $tx]);

        return __('Golomt took the token.');
    }

    public function createInvoice(Integration $integration, array $invoice): array
    {
        // Golomt's transaction id: letters and digits only.
        $tx = preg_replace('/[^A-Za-z0-9]/', '', $invoice['reference']);
        $amount = number_format((float) $invoice['amount'], 2, '.', '');
        $answer = $this->post($integration, '/api/invoice', [
            'amount' => $amount, 'transactionId' => $tx, 'returnType' => 'GET', 'callback' => $invoice['callback_url'],
            'genToken' => 'N', 'socialDeeplink' => 'Y',
            'checksum' => $this->sign($integration, $tx.$amount.'GET'.$invoice['callback_url']),
        ])->json();
        $golomtInvoice = (string) ($answer['invoice'] ?? '');
        throw_if($golomtInvoice === '' || ! $this->signed($integration, $golomtInvoice.$tx, $answer['checksum'] ?? null), RuntimeException::class,
            __('Golomt did not open the invoice: :reason', ['reason' => $answer['errorDesc'] ?? __('its answer was not signed with your secret key.')]));
        $base = (string) $integration->setting('url', 'https://ecommerce.golomtbank.com');
        $lang = $integration->setting('language') === 'EN' ? 'EN' : 'MN';
        $deeplink = is_string($answer['socialDeeplink'] ?? null) && preg_match('/^[a-z][a-z0-9+.-]*:/i', $answer['socialDeeplink']) && ! preg_match('/^(javascript|data|vbscript):/i', $answer['socialDeeplink']) ? $answer['socialDeeplink'] : null;

        return [
            // Status is asked by our transaction id.
            'invoice_id' => $tx,
            // Scanned with a phone, it opens SocialPay's page for the invoice.
            'qr_text' => "{$base}/socialpay/{$lang}/{$golomtInvoice}",
            'qr_image' => null,
            'pay_url' => "{$base}/payment/{$lang}/{$golomtInvoice}",
            'app_links' => $deeplink ? [['name' => 'SocialPay', 'logo' => null, 'link' => $deeplink]] : [],
        ];
    }

    public function paymentStatus(Integration $integration, string $invoiceId): array
    {
        $answer = $this->post($integration, '/api/inquiry', ['checksum' => $this->sign($integration, $invoiceId.$invoiceId), 'transactionId' => $invoiceId])->json() ?? [];
        if (($answer['errorCode'] ?? null) !== '000') {
            return ['paid_amount' => '0.00', 'payment_id' => null];
        }
        $token = (string) ($answer['token'] ?? '');
        $signedPart = $invoiceId.$answer['errorCode'].($answer['amount'] ?? '').$token;
        throw_unless($this->signed($integration, $signedPart, $answer['checksum'] ?? null), RuntimeException::class, __('Golomt’s answer was not signed with your secret key.'));

        return ['paid_amount' => number_format((float) ($answer['amount'] ?? 0), 2, '.', ''), 'payment_id' => $invoiceId];
    }

    /** Golomt has no way to cancel an invoice; it just goes unpaid. */
    public function cancel(Integration $integration, string $invoiceId): void {}

    private function sign(Integration $integration, string $data): string
    {
        return hash_hmac('sha256', $data, (string) $integration->secret('secret'));
    }

    private function signed(Integration $integration, string $data, mixed $checksum): bool
    {
        return is_string($checksum) && hash_equals($this->sign($integration, $data), strtolower($checksum));
    }

    private function post(Integration $integration, string $path, array $body): Response
    {
        try {
            $response = Http::timeout(20)->acceptJson()->asJson()->withoutRedirecting()->withToken((string) $integration->secret('token'))
                ->post(rtrim((string) $integration->setting('url', 'https://ecommerce.golomtbank.com'), '/').$path, $body);
        } catch (ConnectionException) {
            throw new RuntimeException(__('Golomt could not be reached.'));
        }
        throw_if(in_array($response->status(), [401, 403], true), RuntimeException::class, __('Golomt refused the bearer token.'));
        throw_if($response->failed(), RuntimeException::class, 'Golomt: '.Str::limit((string) ($response->json('errorDesc') ?? $response->json('message') ?? 'HTTP '.$response->status()), 300));

        return $response;
    }
}
