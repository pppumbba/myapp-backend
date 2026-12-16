<?php

namespace App\Support;

use App\Models\Integration;
use App\Models\Meta;
use App\Models\User;
use App\Support\Integrations\Integrations;
use App\Support\Integrations\PaymentProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Payments taken on record forms. A form's json_config.pay names the amount field, what marks
 * a record paid (set_field = set_value), an optional description field and payment integration
 * (else the first one switched on). Opening a payment makes an invoice with the provider (QPay)
 * kept in payment_requests; when the provider says it is paid in full the record is marked paid,
 * in the record log as source payment. Callbacks are never trusted: the provider is asked.
 */
class RecordPayments
{
    /** A pending invoice for the same record and amount is shown again within this many minutes. */
    private const REUSE_MINUTES = 60;

    /** Pending invoices are checked in the background for this many days. */
    private const CHECK_DAYS = 3;

    /**
     * The form's payment settings, or null when it takes none.
     *
     * @return array{amount_field: string, set_field: string, set_value: string, description_field: ?string, integration_id: ?int}|null
     */
    public static function settings(Meta $meta): ?array
    {
        $pay = $meta->json_config['pay'] ?? null;
        if (! is_array($pay) || empty($pay['amount_field']) || empty($pay['set_field']) || ! isset($pay['set_value']) || (string) $pay['set_value'] === '') {
            return null;
        }

        return [
            'amount_field' => (string) $pay['amount_field'],
            'set_field' => (string) $pay['set_field'],
            'set_value' => (string) $pay['set_value'],
            'description_field' => ! empty($pay['description_field']) ? (string) $pay['description_field'] : null,
            'integration_id' => ! empty($pay['integration_id']) ? (int) $pay['integration_id'] : null,
        ];
    }

    /** Opens (or shows again) a payment for one record of the form. */
    public static function open(Meta $meta, string $recordId, ?User $user): object
    {
        $pay = self::settings($meta) ?? throw new RuntimeException(__('This form takes no payments.'));
        $target = RecordTarget::of($meta->id, array_values(array_filter([$pay['amount_field'], $pay['set_field'], $pay['description_field']])));
        $record = DB::table($target['table'])->where($target['key'], $recordId)->first() ?? throw new RuntimeException(__('That record no longer exists.'));
        throw_if((string) $record->{$pay['set_field']} === $pay['set_value'], RuntimeException::class, __('This record is already paid.'));
        $amount = round((float) $record->{$pay['amount_field']}, 2);
        throw_if($amount <= 0, RuntimeException::class, __('There is no amount to pay.'));
        $amount = number_format($amount, 2, '.', '');

        $pending = DB::table('payment_requests')->where('meta_id', $meta->id)->where('record_id', $recordId)->where('status', 'pending')
            ->whereNotNull('invoice_id')->where('created_at', '>=', now()->subMinutes(self::REUSE_MINUTES))->latest('id')->first();
        if ($pending && number_format((float) $pending->amount, 2, '.', '') === $amount) {
            return self::refresh($pending);
        }
        // An older invoice for another amount (the record changed) is no longer offered.
        foreach (DB::table('payment_requests')->where('meta_id', $meta->id)->where('record_id', $recordId)->where('status', 'pending')->get() as $old) {
            self::cancel($old);
        }

        $integration = self::integration($pay['integration_id']);
        $provider = $integration->provider();
        $description = $pay['description_field'] ? trim((string) $record->{$pay['description_field']}) : '';
        $id = DB::table('payment_requests')->insertGetId([
            'integration_id' => $integration->id, 'meta_id' => $meta->id, 'record_id' => $recordId, 'amount' => $amount, 'currency' => 'MNT',
            'description' => mb_substr($description !== '' ? $description : $meta->name.' #'.$recordId, 0, 255), 'status' => 'pending',
            'provider' => $integration->provider, 'callback_token' => Str::random(48), 'created_by' => $user?->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $row = DB::table('payment_requests')->find($id);
        try {
            $invoice = $integration->track(fn () => $provider->createInvoice($integration, [
                'amount' => $amount, 'description' => $row->description, 'reference' => (CustomerSchema::current()?->code ?? 'c').'-'.$id,
                'callback_url' => self::callbackUrl($row),
            ]));
        } catch (Throwable $e) {
            DB::table('payment_requests')->where('id', $id)->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 1000), 'updated_at' => now()]);
            throw new RuntimeException($e->getMessage());
        }
        DB::table('payment_requests')->where('id', $id)->update([
            'invoice_id' => $invoice['invoice_id'], 'qr_text' => $invoice['qr_text'], 'qr_image' => $invoice['qr_image'], 'pay_url' => $invoice['pay_url'],
            'app_links' => json_encode($invoice['app_links'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'updated_at' => now(),
        ]);

        return DB::table('payment_requests')->find($id);
    }

    /** Asks the provider about a pending payment; paid in full marks the record paid. */
    public static function refresh(object $row): object
    {
        if ($row->status !== 'pending' || ! $row->invoice_id) {
            return $row;
        }
        $integration = Integration::find($row->integration_id);
        $provider = $integration?->provider();
        if (! $provider instanceof PaymentProvider) {
            return $row;
        }
        try {
            $result = $integration->track(fn () => $provider->paymentStatus($integration, $row->invoice_id));
        } catch (Throwable $e) {
            DB::table('payment_requests')->where('id', $row->id)->update(['checked_at' => now(), 'error' => mb_substr($e->getMessage(), 0, 1000), 'updated_at' => now()]);

            return DB::table('payment_requests')->find($row->id);
        }
        DB::table('payment_requests')->where('id', $row->id)->update(['checked_at' => now(), 'error' => null, 'updated_at' => now()]);
        if ((float) $result['paid_amount'] + 0.001 >= (float) $row->amount) {
            self::markPaid($row->id, $result['paid_amount'], $result['payment_id']);
        }

        return DB::table('payment_requests')->find($row->id);
    }

    /** Pending payments of the last days, asked about (the scheduled check, in case a callback was missed). */
    public static function checkPending(): int
    {
        $paid = 0;
        foreach (DB::table('payment_requests')->where('status', 'pending')->whereNotNull('invoice_id')->where('created_at', '>=', now()->subDays(self::CHECK_DAYS))->orderBy('id')->limit(500)->get() as $row) {
            $paid += self::refresh($row)->status === 'paid' ? 1 : 0;
        }

        return $paid;
    }

    public static function cancel(object $row): void
    {
        if ($row->status !== 'pending') {
            return;
        }
        $integration = Integration::find($row->integration_id);
        $provider = $integration?->provider();
        if ($row->invoice_id && $provider instanceof PaymentProvider) {
            $provider->cancel($integration, $row->invoice_id);
        }
        DB::table('payment_requests')->where('id', $row->id)->where('status', 'pending')->update(['status' => 'cancelled', 'updated_at' => now()]);
    }

    /** Marks the payment and its record paid, once. The record is left as it is if it is already paid or gone. */
    private static function markPaid(int $id, string $paidAmount, ?string $paymentId): void
    {
        DB::transaction(function () use ($id, $paidAmount, $paymentId) {
            $row = DB::table('payment_requests')->lockForUpdate()->find($id);
            if (! $row || $row->status === 'paid') {
                return;
            }
            DB::table('payment_requests')->where('id', $id)->update([
                'status' => 'paid', 'paid_amount' => $paidAmount, 'provider_payment_id' => $paymentId, 'paid_at' => now(), 'updated_at' => now(),
            ]);
            $meta = Meta::find($row->meta_id);
            $pay = $meta ? self::settings($meta) : null;
            if (! $pay) {
                return;
            }
            $target = RecordTarget::of($meta->id, [$pay['set_field']]);
            $before = DB::table($target['table'])->where($target['key'], $row->record_id)->lockForUpdate()->first();
            if (! $before || (string) $before->{$pay['set_field']} === $pay['set_value']) {
                return;
            }
            DB::table($target['table'])->where($target['key'], $row->record_id)->update([$pay['set_field'] => $pay['set_value']]);
            if (RecordLog::enabled($meta) && is_numeric($row->record_id)) {
                $after = DB::table($target['table'])->where($target['key'], $row->record_id)->first();
                RecordLog::as('payment', fn () => RecordLog::write($meta, $target['table'], (int) $row->record_id, 'updated', (array) $before, (array) $after, [], null));
            }
        });
    }

    private static function integration(?int $id): Integration
    {
        $integration = $id
            ? Integration::whereKey($id)->where('is_active', true)->first()
            : Integrations::active('payment');
        throw_unless($integration && $integration->provider() instanceof PaymentProvider, RuntimeException::class, __('No payment gateway is switched on. Add QPay under Integrations.'));

        return $integration;
    }

    /** Where the provider calls back: the company by its code, the payment by its secret token. */
    private static function callbackUrl(object $row): string
    {
        return url('/api/payments/callback/'.rawurlencode(CustomerSchema::current()?->code ?? (string) config('customers.first_code')).'/'.$row->callback_token);
    }

    /** What the form shows: no token, no ids of the provider's beyond what the payer sees. */
    public static function toApi(object $row): array
    {
        return [
            'id' => $row->id, 'meta_id' => $row->meta_id, 'record_id' => $row->record_id, 'status' => $row->status,
            'amount' => $row->amount, 'currency' => $row->currency, 'description' => $row->description, 'provider' => $row->provider,
            'qr_image' => $row->qr_image, 'qr_text' => $row->qr_text, 'pay_url' => $row->pay_url,
            'app_links' => $row->app_links ? json_decode($row->app_links, true) : [], 'paid_at' => $row->paid_at, 'error' => $row->error, 'created_at' => $row->created_at,
        ];
    }
}
