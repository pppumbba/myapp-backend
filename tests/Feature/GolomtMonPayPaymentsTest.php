<?php

namespace Tests\Feature;

use App\Models\Meta;
use App\Models\User;
use Database\Seeders\ProcurementDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Record payments through Golomt e-commerce and MonPay. Their answers are made up in the shapes
 * the open-source clients show (Golomt's signed with the made-up secret, as Golomt signs them).
 */
class GolomtMonPayPaymentsTest extends TestCase
{
    use RefreshDatabase;

    private Meta $form;

    private int $order;

    /** What the gateway says now: paid or not. */
    private bool $paid = false;

    private bool $badSignature = false;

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

    private function refresh(int $id): void
    {
        DB::table('payment_requests')->update(['checked_at' => now()->subMinute()]);
        $this->getJson("/api/payment-requests/{$id}")->assertOk();
    }

    public function test_golomt_opens_a_signed_invoice_and_its_signed_inquiry_marks_the_record_paid(): void
    {
        $sign = fn (string $data) => hash_hmac('sha256', $data, 'gsecret');
        Http::fake([
            'ecommerce.golomtbank.com/api/invoice' => function (Request $r) use ($sign) {
                return Http::response(['invoice' => 'GINV1', 'transactionId' => $r['transactionId'], 'checksum' => $sign('GINV1'.$r['transactionId']), 'socialDeeplink' => 'socialpay-payment://key=GINV1', 'errorCode' => '000']);
            },
            'ecommerce.golomtbank.com/api/inquiry' => function (Request $r) use ($sign) {
                $tx = $r['transactionId'];

                return Http::response($this->paid
                    ? ['transactionId' => $tx, 'errorCode' => '000', 'amount' => '150000.00', 'status' => 'SENT', 'checksum' => $this->badSignature ? 'forged' : $sign($tx.'000150000.00')]
                    : ['transactionId' => $tx, 'errorCode' => '101', 'errorDesc' => 'Pending', 'amount' => '150000.00', 'checksum' => '']);
            },
        ]);
        $this->postJson('/api/integrations', ['provider' => 'golomt_pay', 'settings' => [], 'secrets' => ['token' => 'gtok', 'secret' => 'gsecret']])->assertCreated();

        $request = $this->postJson("/api/metas/{$this->form->id}/records/{$this->order}/payment")->assertOk()
            ->assertJsonPath('pay_url', 'https://ecommerce.golomtbank.com/payment/MN/GINV1')->assertJsonPath('qr_text', 'https://ecommerce.golomtbank.com/socialpay/MN/GINV1')
            ->assertJsonPath('app_links.0.link', 'socialpay-payment://key=GINV1')->json();
        Http::assertSent(function (Request $r) use ($sign) {
            return str_ends_with($r->url(), '/api/invoice') && $r['amount'] === '150000.00' && ctype_alnum($r['transactionId']) && $r['returnType'] === 'GET'
                && $r['checksum'] === $sign($r['transactionId'].'150000.00GET'.$r['callback']) && $r->hasHeader('Authorization', 'Bearer gtok');
        });

        $this->refresh($request['id']);
        $this->assertSame('sent', DB::table('proc_purchase_orders')->where('id', $this->order)->value('status'));

        // An answer not signed with the secret is not believed.
        $this->paid = true;
        $this->badSignature = true;
        $this->refresh($request['id']);
        $this->assertSame('sent', DB::table('proc_purchase_orders')->where('id', $this->order)->value('status'));

        $this->badSignature = false;
        $this->refresh($request['id']);
        $this->assertSame('paid', DB::table('proc_purchase_orders')->where('id', $this->order)->value('status'));
    }

    public function test_monpay_opens_an_invoice_page_and_paid_marks_the_record_paid(): void
    {
        Http::fake([
            'z-wallet.monpay.mn/v2/oauth/token' => Http::response(['access_token' => 'mtok', 'token_type' => 'Bearer', 'expires_in' => 1800]),
            'z-wallet.monpay.mn/v2/api/oauth/invoice/cancel*' => Http::response(['code' => 'OK', 'intCode' => 0, 'result' => ['status' => 'CANCELED']]),
            'z-wallet.monpay.mn/v2/api/oauth/invoice/*' => fn () => Http::response(['code' => 'OK', 'intCode' => 0, 'result' => ['id' => 555, 'amount' => 150000, 'status' => $this->paid ? 'PAID' : 'NEW', 'txnId' => $this->paid ? 'T-9' : null]]),
            'z-wallet.monpay.mn/v2/api/oauth/invoice' => Http::response(['code' => 'OK', 'intCode' => 0, 'info' => 'ok', 'result' => ['id' => 555, 'amount' => 150000, 'status' => 'NEW']]),
        ]);
        $this->postJson('/api/integrations', ['provider' => 'monpay', 'settings' => ['client_id' => 'app', 'receiver' => 'shop_branch', 'redirect_uri' => 'https://shop.example/paid'], 'secrets' => ['client_secret' => 'ms']])->assertCreated();

        $request = $this->postJson("/api/metas/{$this->form->id}/records/{$this->order}/payment")->assertOk()
            ->assertJsonPath('pay_url', 'https://z-wallet.monpay.mn/v2/invoice/555')->json();
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/api/oauth/invoice') && $r['receiver'] === 'shop_branch' && $r['invoiceType'] === 'P2B'
            && (float) $r['amount'] === 150000.0 && str_contains($r['clientServiceUrl'], '/api/payments/callback/') && $r->hasHeader('Authorization', 'Bearer mtok'));

        $this->refresh($request['id']);
        $this->assertSame('sent', DB::table('proc_purchase_orders')->where('id', $this->order)->value('status'));
        $this->paid = true;
        $this->refresh($request['id']);
        $this->assertSame('paid', DB::table('proc_purchase_orders')->where('id', $this->order)->value('status'));

        $this->postJson('/api/integrations', ['provider' => 'monpay', 'settings' => ['client_id' => 'a', 'receiver' => 'b', 'redirect_uri' => 'http://x'], 'secrets' => ['client_secret' => 'c']])
            ->assertUnprocessable()->assertJsonValidationErrors(['settings.redirect_uri']);
    }
}
