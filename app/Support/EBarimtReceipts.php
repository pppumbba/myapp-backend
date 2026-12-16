<?php

namespace App\Support;

use App\Models\Integration;
use App\Models\Meta;
use App\Models\User;
use App\Support\Integrations\EBarimt;
use App\Support\Integrations\Integrations;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * E-barimt receipts for records of a form set up for them (json_config.ebarimt). The items come
 * from the record's lines (a detail with name, quantity and price fields) or, without lines, one
 * item for the amount field. Prices include every tax: VAT is a tenth of the price before taxes,
 * city tax (НХАТ) 1 or 2 % of it, so 1,110 with both is 1,000 + 100 VAT + 10 city tax.
 * A person's receipt (B2C) may go to their ebarimt number; a company's (B2B) needs its TIN,
 * found from its register number. One receipt per record until it is returned.
 */
class EBarimtReceipts
{
    public const TAX_TYPES = ['VAT_ABLE', 'VAT_FREE', 'VAT_ZERO', 'NO_VAT'];

    public const PAYMENT_CODES = ['CASH', 'PAYMENT_CARD'];

    /**
     * The form's settings, or null when it issues no receipts.
     *
     * @return array{integration_id: ?int, amount_field: ?string, item_name: ?string, lines: ?array{detail: string, name_field: string, qty_field: ?string, price_field: string}, tax_type: string, city_tax: float, classification_code: string, tax_product_code: ?string, measure_unit: string, customer_field: ?string}|null
     */
    public static function settings(Meta $meta): ?array
    {
        $s = $meta->json_config['ebarimt'] ?? null;
        if (! is_array($s)) {
            return null;
        }
        $lines = is_array($s['lines'] ?? null) && ! empty($s['lines']['detail']) && ! empty($s['lines']['name_field']) && ! empty($s['lines']['price_field'])
            ? ['detail' => (string) $s['lines']['detail'], 'name_field' => (string) $s['lines']['name_field'], 'qty_field' => ($s['lines']['qty_field'] ?? null) ?: null, 'price_field' => (string) $s['lines']['price_field']]
            : null;
        if (! $lines && empty($s['amount_field'])) {
            return null;
        }

        return [
            'integration_id' => ! empty($s['integration_id']) ? (int) $s['integration_id'] : null,
            'amount_field' => ($s['amount_field'] ?? null) ?: null,
            'item_name' => trim((string) ($s['item_name'] ?? '')) ?: null,
            'lines' => $lines,
            'tax_type' => in_array($s['tax_type'] ?? null, self::TAX_TYPES, true) ? $s['tax_type'] : 'VAT_ABLE',
            'city_tax' => in_array((float) ($s['city_tax'] ?? 0), [0.0, 1.0, 2.0], true) ? (float) ($s['city_tax'] ?? 0) : 0.0,
            'classification_code' => trim((string) ($s['classification_code'] ?? '')),
            'tax_product_code' => trim((string) ($s['tax_product_code'] ?? '')) ?: null,
            'measure_unit' => trim((string) ($s['measure_unit'] ?? '')) ?: 'ш',
            'customer_field' => ($s['customer_field'] ?? null) ?: null,
        ];
    }

    /**
     * What a receipt for the record would hold, as the person sees it before issuing, and the
     * customer number the record has.
     *
     * @return array{items: list<array<string, mixed>>, total_amount: float, total_vat: float, total_city_tax: float, tax_type: string, customer: ?string}
     */
    public static function draft(Meta $meta, string $recordId, ?User $user): array
    {
        $s = self::settings($meta) ?? throw new RuntimeException(__('This form issues no e-barimt receipts.'));
        $record = Documents::record($meta, $recordId, $user);
        $text = fn (array $values, array $names, string $field) => trim((string) ($names[$field] ?? $values[$field] ?? ''));

        $raw = [];
        if ($s['lines']) {
            foreach ($record['lines'][$s['lines']['detail']] ?? [] as $line) {
                $qty = $s['lines']['qty_field'] ? (float) ($line['values'][$s['lines']['qty_field']] ?? 0) : 1.0;
                $price = (float) ($line['values'][$s['lines']['price_field']] ?? 0);
                if ($qty != 0 && $price != 0) {
                    $raw[] = ['name' => $text($line['values'], $line['names'], $s['lines']['name_field']) ?: $meta->name, 'qty' => $qty, 'unit_price' => $price];
                }
            }
        } else {
            $amount = (float) ($record['values'][$s['amount_field']] ?? 0);
            if ($amount > 0) {
                $raw[] = ['name' => $s['item_name'] ?? $meta->name, 'qty' => 1.0, 'unit_price' => $amount];
            }
        }
        throw_if($raw === [], RuntimeException::class, __('There is nothing to put on the receipt.'));

        $items = array_map(fn (array $item) => self::taxes($item, $s['tax_type'], $s['city_tax']), $raw);
        $total = round(array_sum(array_column($items, 'total_amount')), 2);
        throw_if($total <= 0, RuntimeException::class, __('There is no amount to put on the receipt.'));

        return [
            'items' => $items, 'total_amount' => $total,
            'total_vat' => round(array_sum(array_column($items, 'total_vat')), 2),
            'total_city_tax' => round(array_sum(array_column($items, 'total_city_tax')), 2),
            'tax_type' => $s['tax_type'],
            'customer' => $s['customer_field'] ? ($text($record['values'], [], $s['customer_field']) ?: null) : null,
        ];
    }

    /**
     * An item's taxes, from a price that includes them all.
     *
     * @param  array{name: string, qty: float, unit_price: float}  $item
     * @return array{name: string, qty: float, unit_price: float, total_amount: float, total_vat: float, total_city_tax: float}
     */
    public static function taxes(array $item, string $taxType, float $cityTax): array
    {
        $total = round($item['qty'] * $item['unit_price'], 2);
        $vatRate = $taxType === 'VAT_ABLE' ? 0.10 : 0.0;
        $base = $total / (1 + $vatRate + $cityTax / 100);

        return $item + ['total_amount' => $total, 'total_vat' => round($base * $vatRate, 2), 'total_city_tax' => round($base * $cityTax / 100, 2)];
    }

    /**
     * Issues the record's receipt. A company customer (register number or TIN) gets a B2B
     * receipt; otherwise a person's, to their ebarimt number when given.
     *
     * @param  array{customer?: ?string, consumer_no?: ?string, payment_code?: ?string}  $input
     */
    public static function issue(Meta $meta, string $recordId, ?User $user, array $input): object
    {
        $s = self::settings($meta) ?? throw new RuntimeException(__('This form issues no e-barimt receipts.'));
        throw_if(DB::table('ebarimt_receipts')->where('meta_id', $meta->id)->where('record_id', $recordId)->where('status', 'issued')->exists(),
            RuntimeException::class, __('This record already has a receipt. Return it first to issue a new one.'));
        throw_if($s['classification_code'] === '', RuntimeException::class, __('Set the product classification code in the form’s E-barimt settings.'));
        $draft = self::draft($meta, $recordId, $user);
        $integration = self::integration($s['integration_id']);
        /** @var EBarimt $provider */
        $provider = $integration->provider();

        $customer = null;
        $number = trim((string) ($input['customer'] ?? ''));
        if ($number !== '') {
            $customer = $integration->track(fn () => $provider->customer($integration, $number))
                ?? throw new RuntimeException(__('No company has the number :number.', ['number' => $number]));
        }
        $consumer = preg_replace('/\D/', '', (string) ($input['consumer_no'] ?? ''));
        $payment = in_array($input['payment_code'] ?? null, self::PAYMENT_CODES, true) ? $input['payment_code'] : 'CASH';

        $body = [
            'totalAmount' => $draft['total_amount'], 'totalVAT' => $draft['total_vat'], 'totalCityTax' => $draft['total_city_tax'],
            'type' => $customer ? 'B2B_RECEIPT' : 'B2C_RECEIPT',
            'receipts' => [[
                'totalAmount' => $draft['total_amount'], 'totalVAT' => $draft['total_vat'], 'totalCityTax' => $draft['total_city_tax'], 'taxType' => $s['tax_type'],
                'items' => array_map(fn (array $item) => array_filter([
                    'name' => mb_substr($item['name'], 0, 250), 'barCodeType' => 'UNDEFINED', 'classificationCode' => $s['classification_code'],
                    'taxProductCode' => $s['tax_type'] === 'VAT_ABLE' ? null : $s['tax_product_code'], 'measureUnit' => $s['measure_unit'],
                    'qty' => $item['qty'], 'unitPrice' => $item['unit_price'], 'totalVAT' => $item['total_vat'], 'totalCityTax' => $item['total_city_tax'], 'totalAmount' => $item['total_amount'],
                ], fn ($v) => $v !== null), $draft['items']),
            ]],
            'payments' => [['code' => $payment, 'status' => 'PAID', 'paidAmount' => $draft['total_amount']]],
        ];
        if ($customer) {
            $body['customerTin'] = $customer['tin'];
        } elseif ($consumer !== '') {
            $body['consumerNo'] = $consumer;
        }

        $id = DB::table('ebarimt_receipts')->insertGetId([
            'integration_id' => $integration->id, 'meta_id' => $meta->id, 'record_id' => $recordId, 'type' => $body['type'],
            'customer_tin' => $customer['tin'] ?? null, 'customer_name' => $customer['name'] ?? null, 'consumer_no' => $consumer ?: null,
            'total_amount' => $draft['total_amount'], 'total_vat' => $draft['total_vat'], 'total_city_tax' => $draft['total_city_tax'],
            'payment_code' => $payment, 'status' => 'pending', 'items' => json_encode($draft['items'], JSON_UNESCAPED_UNICODE),
            'created_by' => $user?->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        try {
            $answer = $integration->track(fn () => $provider->issue($integration, $body));
        } catch (Throwable $e) {
            DB::table('ebarimt_receipts')->where('id', $id)->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 1000), 'updated_at' => now()]);
            throw new RuntimeException($e->getMessage());
        }
        DB::table('ebarimt_receipts')->where('id', $id)->update([
            'status' => 'issued', 'receipt_id' => $answer['id'], 'lottery' => $answer['lottery'], 'qr_data' => $answer['qrData'],
            'receipt_date' => $answer['date'], 'updated_at' => now(),
        ]);

        return DB::table('ebarimt_receipts')->find($id);
    }

    /** Returns an issued receipt (PosAPI cancels it with ebarimt); the row is kept, marked returned. */
    public static function returnReceipt(object $row, ?User $user): object
    {
        throw_unless($row->status === 'issued' && $row->receipt_id, RuntimeException::class, __('Only an issued receipt can be returned.'));
        $integration = Integration::find($row->integration_id);
        $provider = $integration?->provider();
        throw_unless($provider instanceof EBarimt, RuntimeException::class, __('The e-barimt connection this receipt was issued with is gone.'));
        $integration->track(fn () => $provider->returnReceipt($integration, $row->receipt_id, (string) $row->receipt_date));
        DB::table('ebarimt_receipts')->where('id', $row->id)->update(['status' => 'returned', 'returned_at' => now(), 'returned_by' => $user?->id, 'updated_at' => now()]);

        return DB::table('ebarimt_receipts')->find($row->id);
    }

    /** Sends every switched-on PosAPI's waiting receipts to ebarimt.mn. */
    public static function sendAll(): int
    {
        $sent = 0;
        foreach (Integration::where('provider', 'ebarimt')->where('is_active', true)->get() as $integration) {
            try {
                $integration->track(fn () => $integration->provider()->sendData($integration));
                $sent++;
            } catch (Throwable) {
                // Recorded on the integration by track(); PosAPI keeps the receipts and tries again.
            }
        }

        return $sent;
    }

    /** @return array<string, mixed> */
    public static function toApi(object $row): array
    {
        return [
            'id' => $row->id, 'type' => $row->type, 'status' => $row->status, 'receipt_id' => $row->receipt_id, 'lottery' => $row->lottery,
            'qr_data' => $row->qr_data, 'receipt_date' => $row->receipt_date, 'customer_tin' => $row->customer_tin, 'customer_name' => $row->customer_name,
            'consumer_no' => $row->consumer_no, 'total_amount' => (float) $row->total_amount, 'total_vat' => (float) $row->total_vat,
            'total_city_tax' => (float) $row->total_city_tax, 'payment_code' => $row->payment_code, 'items' => json_decode((string) $row->items, true) ?? [],
            'error' => $row->error, 'returned_at' => $row->returned_at, 'created_at' => $row->created_at,
        ];
    }

    public static function integration(?int $id): Integration
    {
        $integration = $id ? Integration::whereKey($id)->where('is_active', true)->first() : Integrations::active('receipt');
        throw_unless($integration && $integration->provider() instanceof EBarimt, RuntimeException::class, __('E-barimt is not switched on. Add it under Integrations.'));

        return $integration;
    }
}
