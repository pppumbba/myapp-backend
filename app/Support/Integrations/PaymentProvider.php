<?php

namespace App\Support\Integrations;

use App\Models\Integration;

/** A payment gateway that opens invoices a customer pays (QR, link, bank app) and says whether they were paid. */
interface PaymentProvider
{
    /**
     * Opens an invoice.
     *
     * @param  array{amount: string, description: string, reference: string, callback_url: string}  $invoice
     * @return array{invoice_id: string, qr_text: ?string, qr_image: ?string, pay_url: ?string, app_links: list<array{name: string, logo: ?string, link: string}>}
     */
    public function createInvoice(Integration $integration, array $invoice): array;

    /**
     * What the provider says was paid on the invoice.
     *
     * @return array{paid_amount: string, payment_id: ?string}
     */
    public function paymentStatus(Integration $integration, string $invoiceId): array;

    /** Cancels an unpaid invoice; a failure is ignored (it expires anyway). */
    public function cancel(Integration $integration, string $invoiceId): void;
}
