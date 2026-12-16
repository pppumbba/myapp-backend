<?php

namespace Tests\Feature;

use App\Models\Meta;
use App\Models\User;
use App\Support\EBarimtReceipts;
use Database\Seeders\ProcurementDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * E-barimt receipts through the company's PosAPI. PosAPI's and ebarimt's answers are made up,
 * shaped as the PosAPI 3.0 guide shows.
 */
class EBarimtTest extends TestCase
{
    use RefreshDatabase;

    private Meta $form;

    private int $order;

    /** What PosAPI says to a new receipt: issued, or refused with this message. */
    private ?string $refuse = null;

    protected function setUp(): void
    {
        parent::setUp();
        Sanctum::actingAs(User::factory()->admin()->create());
        $this->seed(ProcurementDemoSeeder::class);
        $this->form = Meta::where('code', 'proc_order_form')->first();
        $this->order = DB::table('proc_purchase_order_lines')->value('purchase_order_id') ?? DB::table('proc_purchase_orders')->value('id');
        DB::table('proc_purchase_orders')->where('id', $this->order)->update(['total_amount' => 11100]);
        $this->postJson('/api/integrations', ['provider' => 'ebarimt', 'settings' => ['url' => 'http://127.0.0.1:7080/', 'merchant_tin' => '12345678901', 'district_code' => '3505']])->assertCreated();
        Http::fake([
            '127.0.0.1:7080/rest/info' => Http::response(['operatorTIN' => '98765432101', 'posNo' => '10001234', 'merchants' => [['tin' => '12345678901', 'name' => 'Test LLC']]]),
            '127.0.0.1:7080/rest/receipt' => fn (Request $r) => $r->method() === 'DELETE'
                ? Http::response(['status' => 'SUCCESS'])
                : ($this->refuse ? Http::response(['status' => 'ERROR', 'message' => $this->refuse]) : Http::response(['id' => str_repeat('1', 33), 'status' => 'SUCCESS', 'qrData' => '123456789012345678901234567890', 'lottery' => 'AB 12345678', 'date' => '2026-12-16 12:00:00'])),
            '*/api/info/check/getTinInfo*' => Http::response(['msg' => '', 'status' => 200, 'data' => 10987654321]),
            '*/api/info/check/getInfo*' => Http::response(['msg' => '', 'status' => 200, 'data' => ['name' => 'Buyer LLC', 'found' => true, 'vatPayer' => true]]),
        ]);
    }

    private function settings(array $s): void
    {
        $this->form->forceFill(['json_config' => [...($this->form->json_config ?? []), 'ebarimt' => $s + ['tax_type' => 'VAT_ABLE', 'classification_code' => '6511100']]])->save();
    }

    public function test_taxes_come_out_of_prices_that_include_them(): void
    {
        $this->assertSame(['total_amount' => 1110.0, 'total_vat' => 100.0, 'total_city_tax' => 10.0], array_intersect_key(EBarimtReceipts::taxes(['name' => 'x', 'qty' => 1, 'unit_price' => 1110], 'VAT_ABLE', 1), array_flip(['total_amount', 'total_vat', 'total_city_tax'])));
        $this->assertSame(1000.0, EBarimtReceipts::taxes(['name' => 'x', 'qty' => 2, 'unit_price' => 5500], 'VAT_ABLE', 0)['total_vat']);
        $this->assertSame(0.0, EBarimtReceipts::taxes(['name' => 'x', 'qty' => 1, 'unit_price' => 1000], 'VAT_FREE', 0)['total_vat']);
    }

    public function test_a_persons_receipt_for_the_amount_is_issued_once_and_returned(): void
    {
        $this->settings(['amount_field' => 'total_amount', 'item_name' => 'Services', 'city_tax' => 1]);

        $this->getJson("/api/metas/{$this->form->id}/records/{$this->order}/ebarimt")->assertOk()
            ->assertJsonPath('draft.total_amount', 11100)->assertJsonPath('draft.total_vat', 1000)->assertJsonPath('draft.total_city_tax', 100)->assertJsonPath('problem', null);

        $receipt = $this->postJson("/api/metas/{$this->form->id}/records/{$this->order}/ebarimt", ['consumer_no' => '11 223344', 'payment_code' => 'PAYMENT_CARD'])->assertCreated()
            ->assertJsonPath('status', 'issued')->assertJsonPath('type', 'B2C_RECEIPT')->assertJsonPath('lottery', 'AB 12345678')->json();
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/rest/receipt')
            && $r['merchantTin'] === '12345678901' && $r['districtCode'] === '3505' && $r['posNo'] === '10001234' && $r['consumerNo'] === '11223344'
            && $r['totalVAT'] == 1000 && $r['receipts'][0]['items'][0]['name'] === 'Services' && $r['receipts'][0]['items'][0]['classificationCode'] === '6511100'
            && $r['payments'][0]['code'] === 'PAYMENT_CARD' && $r['receipts'][0]['merchantTin'] === '12345678901');

        $this->postJson("/api/metas/{$this->form->id}/records/{$this->order}/ebarimt")->assertUnprocessable();

        $this->postJson("/api/ebarimt-receipts/{$receipt['id']}/return")->assertOk()->assertJsonPath('status', 'returned');
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && $r['id'] === str_repeat('1', 33) && $r['date'] === '2026-12-16 12:00:00');
    }

    public function test_a_company_receipt_from_the_order_lines_finds_the_tin_by_register_number(): void
    {
        $this->settings(['lines' => ['detail' => 'lines', 'name_field' => 'item_id', 'qty_field' => 'quantity', 'price_field' => 'unit_price']]);
        $lines = DB::table('proc_purchase_order_lines')->where('purchase_order_id', $this->order)->get();
        $this->assertNotEmpty($lines);

        $draft = $this->getJson("/api/metas/{$this->form->id}/records/{$this->order}/ebarimt")->assertOk()->json('draft');
        $this->assertCount($lines->count(), $draft['items']);
        $this->assertNotSame('', $draft['items'][0]['name']);
        $this->assertEqualsWithDelta($lines->sum(fn ($l) => $l->quantity * $l->unit_price), $draft['total_amount'], 0.01);

        $this->getJson("/api/metas/{$this->form->id}/ebarimt/customer?number=ab1234567")->assertOk()->assertJson(['tin' => '10987654321', 'name' => 'Buyer LLC']);
        $this->postJson("/api/metas/{$this->form->id}/records/{$this->order}/ebarimt", ['customer' => 'АБ1234567'])->assertCreated()
            ->assertJsonPath('type', 'B2B_RECEIPT')->assertJsonPath('customer_tin', '10987654321')->assertJsonPath('customer_name', 'Buyer LLC');
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/rest/receipt') && $r['customerTin'] === '10987654321' && ! isset($r['consumerNo']));
    }

    public function test_a_refused_receipt_is_kept_as_failed_and_a_form_without_settings_issues_none(): void
    {
        $this->postJson("/api/metas/{$this->form->id}/records/{$this->order}/ebarimt")->assertUnprocessable()->assertJsonPath('message', 'This form issues no e-barimt receipts.');

        $this->settings(['amount_field' => 'total_amount']);
        $this->refuse = 'Merchant not registered';
        $this->postJson("/api/metas/{$this->form->id}/records/{$this->order}/ebarimt")->assertUnprocessable()->assertJsonPath('message', 'E-barimt refused the receipt: Merchant not registered');
        $this->assertSame('failed', DB::table('ebarimt_receipts')->value('status'));
    }

    public function test_the_connection_checks_its_settings_and_that_the_merchant_approved_posapi(): void
    {
        $this->postJson('/api/integrations', ['provider' => 'ebarimt', 'settings' => ['url' => 'ftp://x', 'merchant_tin' => '123', 'district_code' => '35']])
            ->assertUnprocessable()->assertJsonValidationErrors(['settings.url', 'settings.merchant_tin', 'settings.district_code']);

        $id = DB::table('integrations')->where('provider', 'ebarimt')->value('id');
        $this->postJson("/api/integrations/{$id}/test")->assertOk()->assertJsonPath('message', 'PosAPI is running (POS 10001234) and can issue receipts for 12345678901.');
    }
}
