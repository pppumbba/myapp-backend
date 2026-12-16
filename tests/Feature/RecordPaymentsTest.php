<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Meta;
use App\Models\User;
use App\Support\CustomerSchema;
use App\Support\RecordPayments;
use Database\Seeders\ProcurementDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Payments on record forms through QPay. QPay's answers are made up, shaped as its v2 docs show. */
class RecordPaymentsTest extends TestCase
{
    use RefreshDatabase;

    private Meta $form;

    private int $order;

    protected function setUp(): void
    {
        parent::setUp();
        Sanctum::actingAs(User::factory()->admin()->create());
        $this->seed(ProcurementDemoSeeder::class);
        $this->form = Meta::where('code', 'proc_order_form')->first();
        $this->form->forceFill(['json_config' => [...($this->form->json_config ?? []), 'pay' => ['amount_field' => 'total_amount', 'set_field' => 'status', 'set_value' => 'paid', 'description_field' => 'po_number']]])->save();
        $this->order = DB::table('proc_purchase_orders')->value('id');
        DB::table('proc_purchase_orders')->where('id', $this->order)->update(['po_number' => 'PO-77', 'total_amount' => 150000, 'status' => 'sent']);
    }

    /** What QPay says was paid; the fake reads it on every check. */
    private float $paid = 0;

    private bool $faked = false;

    private function qpay(float $paid = 0): void
    {
        $this->paid = $paid;
        if ($this->faked) {
            return;
        }
        $this->faked = true;
        Http::fake([
            'merchant.qpay.mn/v2/auth/token' => Http::response(['access_token' => 'qtok', 'expires_in' => time() + 86400]),
            'merchant.qpay.mn/v2/invoice' => Http::response(['invoice_id' => 'inv-1', 'qr_text' => '0002010102', 'qr_image' => 'iVBORw0KGgo=', 'qPay_shortUrl' => 'https://s.qpay.mn/abc',
                'urls' => [['name' => 'khanbank', 'description' => 'Khan bank', 'logo' => 'https://qpay.mn/q/logo/khanbank.png', 'link' => 'khanbank://q?qPay_QRcode=0002'], ['name' => 'bad', 'link' => 'javascript:alert(1)']]]),
            'merchant.qpay.mn/v2/payment/check' => fn () => Http::response(['count' => $this->paid ? 1 : 0, 'paid_amount' => $this->paid, 'rows' => $this->paid ? [['payment_id' => 'pay-9', 'payment_status' => 'PAID', 'payment_amount' => $this->paid]] : []]),
        ]);
    }

    private function addQPay(): void
    {
        $this->postJson('/api/integrations', ['provider' => 'qpay', 'settings' => ['client_id' => 'merchant', 'invoice_code' => 'TEST_INVOICE'], 'secrets' => ['client_secret' => 'qsecret']])->assertCreated();
    }

    public function test_a_record_gets_a_qr_invoice_and_is_marked_paid_when_qpay_says_so(): void
    {
        $this->addQPay();
        $this->qpay();

        $request = $this->postJson("/api/metas/{$this->form->id}/records/{$this->order}/payment")->assertOk()
            ->assertJsonPath('status', 'pending')->assertJsonPath('qr_image', 'data:image/png;base64,iVBORw0KGgo=')->assertJsonPath('description', 'PO-77')
            ->assertJsonCount(1, 'app_links')->assertJsonMissingPath('callback_token')->json();
        $this->assertSame('150000.00', number_format((float) $request['amount'], 2, '.', ''));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v2/invoice') && $r['invoice_code'] === 'TEST_INVOICE' && (float) $r['amount'] === 150000.0
            && str_contains($r['callback_url'], '/api/payments/callback/') && $r->hasHeader('Authorization', 'Bearer qtok'));

        // Opening it again shows the same invoice.
        $this->postJson("/api/metas/{$this->form->id}/records/{$this->order}/payment")->assertOk()->assertJsonPath('id', $request['id']);
        $this->assertSame(1, DB::table('payment_requests')->count());

        $this->getJson("/api/payment-requests/{$request['id']}")->assertOk()->assertJsonPath('status', 'pending');
        $this->assertSame('sent', DB::table('proc_purchase_orders')->where('id', $this->order)->value('status'));

        $this->qpay(150000);
        DB::table('payment_requests')->update(['checked_at' => now()->subMinute()]);
        $this->getJson("/api/payment-requests/{$request['id']}")->assertOk()->assertJsonPath('status', 'paid');
        $this->assertSame('paid', DB::table('proc_purchase_orders')->where('id', $this->order)->value('status'));
        $this->postJson("/api/metas/{$this->form->id}/records/{$this->order}/payment")->assertUnprocessable()->assertJsonPath('message', 'This record is already paid.');
    }

    public function test_the_callback_asks_qpay_and_a_part_payment_is_not_enough(): void
    {
        $customer = Customer::create(['code' => 'shop', 'name' => 'Shop', 'schema_name' => 'cust_shop']);
        $this->addQPay();
        $this->qpay();
        $row = CustomerSchema::run($customer, fn () => RecordPayments::open($this->form, (string) $this->order, null));
        $this->assertStringContainsString('/api/payments/callback/shop/'.$row->callback_token, Http::recorded()[1][0]['callback_url']);

        $this->qpay(100000);
        $this->post("/api/payments/callback/shop/{$row->callback_token}")->assertOk()->assertSee('SUCCESS');
        $this->assertSame('pending', DB::table('payment_requests')->value('status'));

        $this->qpay(150000);
        $this->get("/api/payments/callback/shop/{$row->callback_token}")->assertOk();
        $this->assertSame('paid', DB::table('payment_requests')->value('status'));
        $this->assertSame('paid', DB::table('proc_purchase_orders')->where('id', $this->order)->value('status'));
        // A made-up token or company changes nothing and says the same.
        $this->post('/api/payments/callback/nobody/'.str_repeat('a', 48))->assertOk()->assertSee('SUCCESS');
    }

    public function test_a_changed_amount_opens_a_new_invoice_and_cancels_the_old(): void
    {
        $this->addQPay();
        $this->qpay();
        $first = $this->postJson("/api/metas/{$this->form->id}/records/{$this->order}/payment")->assertOk()->json('id');
        DB::table('proc_purchase_orders')->where('id', $this->order)->update(['total_amount' => 175000]);

        $second = $this->postJson("/api/metas/{$this->form->id}/records/{$this->order}/payment")->assertOk()->json('id');

        $this->assertNotSame($first, $second);
        $this->assertSame('cancelled', DB::table('payment_requests')->where('id', $first)->value('status'));
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/v2/invoice/inv-1'));
    }

    public function test_forms_without_settings_or_gateways_and_people_without_access_get_nothing(): void
    {
        $this->qpay();
        $this->postJson("/api/metas/{$this->form->id}/records/{$this->order}/payment")->assertUnprocessable()->assertJsonPath('message', 'No payment gateway is switched on. Add QPay under Integrations.');

        $this->form->forceFill(['json_config' => array_diff_key($this->form->json_config, ['pay' => 1])])->save();
        $this->addQPay();
        $this->postJson("/api/metas/{$this->form->id}/records/{$this->order}/payment")->assertUnprocessable()->assertJsonPath('message', 'This form takes no payments.');

        Sanctum::actingAs(User::factory()->create());
        $this->postJson("/api/metas/{$this->form->id}/records/{$this->order}/payment")->assertForbidden();
        $this->getJson('/api/integrations/payments')->assertForbidden();
    }
}
