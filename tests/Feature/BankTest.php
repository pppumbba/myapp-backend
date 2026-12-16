<?php

namespace Tests\Feature;

use App\Models\Meta;
use App\Models\User;
use App\Support\Banks;
use App\Support\BankStatementImport;
use App\Support\Integrations\GolomtBank;
use Database\Seeders\ProcurementDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Bank statements and payment matching. The banks' answers are made up, shaped as the unofficial SDKs describe them. */
class BankTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'K3y0f16Chars!abc';

    private const IV = 'Iv0f16Characters';

    protected function setUp(): void
    {
        parent::setUp();
        Sanctum::actingAs(User::factory()->admin()->create());
    }

    private function khan(): int
    {
        return $this->postJson('/api/integrations', ['provider' => 'khan_bank', 'settings' => ['username' => 'corp-user'], 'secrets' => ['password' => 'corp-pass']])->assertCreated()->json('id');
    }

    private function fakeKhan(): void
    {
        Http::fake([
            'api.khanbank.com/v1/auth/token*' => Http::response(['access_token' => 'tok-1', 'access_token_expires_in' => 1799]),
            'api.khanbank.com/v1/accounts/' => Http::response(['accounts' => [
                ['number' => '5001234567', 'type' => 'D', 'currency' => 'MNT', 'name' => 'Main account', 'ibanAcctNo' => 'MN12000500'],
                ['number' => '9000000001', 'type' => 'L', 'currency' => 'MNT', 'name' => 'Loan'],
            ]]),
            'api.khanbank.com/v1/statements/*' => Http::response(['account' => '5001234567', 'currency' => 'MNT', 'total' => ['count' => 2], 'transactions' => [
                ['record' => 101, 'tranDate' => '2026-12-15', 'time' => '09301500', 'amount' => 250000, 'debit' => 0, 'balance' => 1250000, 'description' => 'Tulbur PO-2026-001 ABC LLC', 'relatedAccount' => '4400112233', 'journal' => 7781],
                ['record' => 102, 'tranDate' => '2026-12-16', 'time' => '11000000', 'amount' => 0, 'debit' => 30000, 'balance' => 1220000, 'description' => 'Fee'],
            ]]),
        ]);
    }

    public function test_khan_statements_are_read_once_with_in_and_out_lines(): void
    {
        $integration = $this->khan();
        $this->fakeKhan();

        $this->assertSame(['accounts' => 1, 'lines' => 2, 'failed' => 0, 'matched' => 0], Banks::readAll());
        // Read again: the same lines are not kept twice.
        $this->assertSame(0, Banks::readAll()['lines']);

        $this->assertSame(['5001234567'], DB::table('bank_accounts')->pluck('account_number')->all());
        $in = DB::table('bank_transactions')->where('bank_ref', '101')->first();
        $this->assertSame(['in', '250000.00', '2026-12-15 09:30:15', '4400112233', 'MNT'], [$in->direction, number_format((float) $in->amount, 2, '.', ''), (string) $in->posted_at, $in->counterparty_account, $in->currency]);
        $this->assertSame(['out', 30000.0], [DB::table('bank_transactions')->where('bank_ref', '102')->value('direction'), (float) DB::table('bank_transactions')->where('bank_ref', '102')->value('amount')]);

        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/v1/auth/token?grant_type=client_credentials') && $r->hasHeader('Authorization', 'Basic '.base64_encode('corp-user:corp-pass')));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/v1/statements/5001234567?') && str_contains($r->url(), 'size=100') && $r->hasHeader('Authorization', 'Bearer tok-1'));
        $this->assertNotNull(DB::table('bank_accounts')->value('read_until'));
        $this->assertSame($integration, (int) DB::table('bank_accounts')->value('integration_id'));
    }

    public function test_golomt_requests_are_signed_and_its_encrypted_answers_read(): void
    {
        $this->postJson('/api/integrations', ['provider' => 'golomt_bank', 'settings' => ['username' => 'gb-user', 'register_no' => '1234567'], 'secrets' => ['password' => 'gb-pass', 'session_key' => 'short', 'iv_key' => self::IV]])
            ->assertUnprocessable()->assertJsonValidationErrors('secrets.session_key');
        $this->postJson('/api/integrations', ['provider' => 'golomt_bank', 'settings' => ['username' => 'gb-user', 'register_no' => '1234567'], 'secrets' => ['password' => 'gb-pass', 'session_key' => self::KEY, 'iv_key' => self::IV]])->assertCreated();
        $enc = fn (array $data) => GolomtBank::encrypt(json_encode($data), self::KEY, self::IV);
        Http::fake([
            'openbank.golomtbank.com/api/v1/auth/login' => Http::response(['token' => 'gtok', 'refreshToken' => 'r', 'expiresIn' => 300]),
            'openbank.golomtbank.com/api/v1/account/list*' => Http::response($enc(['operAccounts' => [['accountId' => '1105012345', 'accountName' => 'Operating', 'currency' => 'MNT']], 'loanAccounts' => [['accountId' => 'L1']]])),
            'openbank.golomtbank.com/api/v1/account/operative/statement/*' => Http::response($enc(['statements' => [
                ['recNum' => 7, 'tranId' => 'T7', 'tranDate' => '2026-12-14', 'tranPostedDate' => '2026-12-14T16:05:00', 'drOrCr' => 'Credit', 'tranAmount' => '99000.50', 'balance' => '500000', 'tranDesc' => 'INV 55', 'accName' => 'Bold Trade', 'accNum' => '1500998877', 'tranCrnCode' => 'MNT'],
                ['recNum' => 8, 'tranId' => 'T8', 'tranPostedDate' => '2026-12-15T10:00:00', 'drOrCr' => 'Debit', 'tranAmount' => 1000, 'tranDesc' => 'Out'],
            ]])),
        ]);

        $this->assertSame(2, Banks::readAll()['lines']);

        $in = DB::table('bank_transactions')->where('bank_ref', '7')->first();
        $this->assertSame(['in', '2026-12-14 16:05:00', 'Bold Trade', '1500998877'], [$in->direction, (string) $in->posted_at, $in->counterparty_name, $in->counterparty_account]);
        $this->assertSame('out', DB::table('bank_transactions')->where('bank_ref', '8')->value('direction'));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v1/auth/login') && $r->hasHeader('X-Golomt-Service', 'LGIN')
            && GolomtBank::decrypt($r['password'], self::KEY, self::IV) === 'gb-pass');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/statement/') && $r->hasHeader('X-Golomt-Service', 'OPERACCTSTA') && $r->hasHeader('Authorization', 'Bearer gtok')
            && GolomtBank::decrypt($r->header('X-Golomt-Checksum')[0], self::KEY, self::IV) === hash('sha256', $r->body())
            && $r['accountId'] === '1105012345' && $r['registerNo'] === '1234567');
    }

    public function test_incoming_money_marks_its_one_order_paid_and_can_be_undone(): void
    {
        $this->seed(ProcurementDemoSeeder::class);
        $order = DB::table('proc_purchase_orders')->first();
        DB::table('proc_purchase_orders')->where('id', $order->id)->update(['po_number' => 'PO-2026-001', 'total_amount' => 250000, 'status' => 'sent']);
        $rule = $this->postJson('/api/bank/rules', ['name' => 'Orders', 'meta_id' => Meta::where('code', 'proc_order_form')->value('id'),
            'reference_field' => 'po_number', 'amount_field' => 'total_amount', 'set_field' => 'status', 'set_value' => 'paid'])->assertCreated()->json('id');
        $this->khan();
        $this->fakeKhan();

        $this->assertSame(1, Banks::readAll()['matched']);

        $this->assertSame('paid', DB::table('proc_purchase_orders')->where('id', $order->id)->value('status'));
        $line = DB::table('bank_transactions')->where('bank_ref', '101')->first();
        $this->assertSame([$rule, $order->id, null], [(int) $line->matched_rule_id, (int) $line->matched_record_id, $line->matched_by]);

        $this->postJson("/api/bank/transactions/{$line->id}/unmatch")->assertOk()->assertJsonPath('matched_record_id', null);
        $this->assertSame('sent', DB::table('proc_purchase_orders')->where('id', $order->id)->value('status'));

        // By hand: the rule suggests the order, and matching it marks it paid again.
        $this->getJson("/api/bank/transactions/{$line->id}/candidates?rule_id={$rule}")->assertOk()
            ->assertJsonFragment(['id' => $order->id, 'reference' => 'PO-2026-001', 'suggested' => true]);
        $this->postJson("/api/bank/transactions/{$line->id}/match", ['rule_id' => $rule, 'record_id' => $order->id])->assertOk();
        $this->assertSame('paid', DB::table('proc_purchase_orders')->where('id', $order->id)->value('status'));
        $this->postJson("/api/bank/transactions/{$line->id}/match", ['rule_id' => $rule, 'record_id' => $order->id])->assertUnprocessable();
    }

    public function test_two_possible_records_leave_the_line_for_a_person(): void
    {
        $this->seed(ProcurementDemoSeeder::class);
        [$a, $b] = DB::table('proc_purchase_orders')->limit(2)->pluck('id')->all();
        DB::table('proc_purchase_orders')->where('id', $a)->update(['po_number' => 'PO-2026-001', 'total_amount' => 250000, 'status' => 'sent']);
        DB::table('proc_purchase_orders')->where('id', $b)->update(['po_number' => 'ABC', 'total_amount' => 250000, 'status' => 'sent']);
        $this->postJson('/api/bank/rules', ['name' => 'Orders', 'meta_id' => Meta::where('code', 'proc_order_form')->value('id'),
            'reference_field' => 'po_number', 'amount_field' => 'total_amount', 'set_field' => 'status', 'set_value' => 'paid'])->assertCreated();
        $this->khan();
        $this->fakeKhan();

        $this->assertSame(0, Banks::readAll()['matched']);
        $this->assertSame(['sent', 'sent'], DB::table('proc_purchase_orders')->whereIn('id', [$a, $b])->pluck('status')->all());
    }

    public function test_rules_must_point_at_real_columns_and_only_admins_use_the_bank(): void
    {
        $this->seed(ProcurementDemoSeeder::class);
        $this->postJson('/api/bank/rules', ['name' => 'x', 'meta_id' => Meta::where('code', 'proc_order_form')->value('id'), 'reference_field' => 'po_number', 'amount_field' => 'no_such_column', 'set_field' => 'status', 'set_value' => 'paid'])
            ->assertUnprocessable()->assertJsonPath('errors.meta_id.0', '"proc_purchase_orders" has no column "no_such_column".');

        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/bank')->assertForbidden();
        $this->getJson('/api/bank/transactions')->assertForbidden();
    }

    public function test_tdb_statements_are_read_with_counterparty_and_signed_debits(): void
    {
        $this->postJson('/api/integrations', ['provider' => 'tdb_bank', 'settings' => ['client_id' => 'cid'], 'secrets' => ['client_secret' => 'a$secret']])->assertCreated();
        Http::fake([
            'api.tdbm.mn/oauth2/token' => Http::response(['success' => true, 'token' => 'h.'.rtrim(strtr(base64_encode(json_encode(['exp' => time() + 300])), '+/', '-_'), '=').'.s']),
            'api.tdbm.mn/accounts' => Http::response(['success' => true, 'data' => [['ACNTNO' => '499001234', 'IBAN' => 'MN0004', 'ACNTNAME' => 'Operating', 'CURCODE' => 'MNT']]]),
            'api.tdbm.mn/accounts/statement/*' => Http::response(['success' => true, 'header' => ['startbalance' => 0], 'txn' => [
                ['txndate' => '2026/12/14', 'refno' => 'TX1', 'txndesc' => 'INV-7 payment', 'credit' => 50000, 'debit' => 0, 'balance' => 50000, 'contacntno' => 'MN11', 'contacntname' => 'Nomin LLC'],
                ['txndate' => '2026/12/15', 'refno' => 'TX2', 'txndesc' => 'Rent', 'credit' => 0, 'debit' => -20000, 'balance' => 30000],
            ]]),
        ]);

        $this->assertSame(2, Banks::readAll()['lines']);

        $in = DB::table('bank_transactions')->where('bank_ref', 'TX1')->first();
        $this->assertSame(['in', 50000.0, '2026-12-14 00:00:00', 'Nomin LLC', 'MN11', 'MNT'], [$in->direction, (float) $in->amount, (string) $in->posted_at, $in->counterparty_name, $in->counterparty_account, $in->currency]);
        $this->assertSame(['out', 20000.0], [DB::table('bank_transactions')->where('bank_ref', 'TX2')->value('direction'), (float) DB::table('bank_transactions')->where('bank_ref', 'TX2')->value('amount')]);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/oauth2/token') && $r['client_id'] === 'cid' && $r['client_secret'] === 'a$secret' && $r['grant_type'] === 'client_credentials');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/accounts/statement/499001234?') && str_contains($r->url(), 'from='.urlencode(now(Banks::TIMEZONE)->subDays(Banks::FIRST_DAYS)->format('Y/m/d'))));
    }

    private function statementCsv(): UploadedFile
    {
        $csv = "Хаан банк - Дансны хуулга\n,,,,\nОгноо,Гүйлгээний утга,Орлого,Зарлага,Үлдэгдэл,Харьцсан данс\n"
            ."2026.12.14 10:15,PO-2026-001 tulbur,\"250,000.00\",,\"1,250,000.00\",5001112222\n"
            ."2026.12.15,Shimtgel,,\"1,200.00\",\"1,248,800.00\",\n"
            ."2026.12.15,Shimtgel,,\"1,200.00\",\"1,247,600.00\",\n"
            .",Нийт,\"250,000.00\",\"2,400.00\",,\n";

        return UploadedFile::fake()->createWithContent('khan.csv', $csv);
    }

    public function test_statement_files_are_read_with_guessed_columns_and_not_doubled(): void
    {
        $preview = $this->post('/api/bank/import/preview', ['file' => $this->statementCsv()])->assertOk()->json();
        $this->assertSame(2, $preview['header_row']);
        $this->assertSame(['header_row' => 2, 'counterparty_account' => 'Харьцсан данс', 'date' => 'Огноо', 'description' => 'Гүйлгээний утга', 'credit' => 'Орлого', 'debit' => 'Зарлага', 'balance' => 'Үлдэгдэл'], $preview['map']);
        $this->assertSame([3, 1], [$preview['total'], $preview['skipped']]);

        $import = fn () => $this->post('/api/bank/import', ['file' => $this->statementCsv(), 'map' => json_encode($preview['map']), 'bank_name' => 'Khan Bank', 'account_number' => '5000000009']);
        $import()->assertOk()->assertJsonPath('new', 3)->assertJsonPath('account.bank_name', 'Khan Bank');
        // The same file again: nothing new, and the same account.
        $import()->assertOk()->assertJsonPath('new', 0);
        $this->assertSame(1, DB::table('bank_accounts')->count());
        $this->assertSame(3, DB::table('bank_transactions')->count());

        $in = DB::table('bank_transactions')->where('direction', 'in')->first();
        $this->assertSame(['2026-12-14 10:15:00', 250000.0, 1250000.0, '5001112222'], [(string) $in->posted_at, (float) $in->amount, (float) $in->balance, $in->counterparty_account]);
        $this->assertSame(2, DB::table('bank_transactions')->where('direction', 'out')->where('amount', 1200)->count());

        // The next file for that account starts from the map it used.
        $account = DB::table('bank_accounts')->value('id');
        $this->post('/api/bank/import/preview', ['file' => $this->statementCsv(), 'account_id' => $account])->assertOk()->assertJsonPath('map.balance', 'Үлдэгдэл');
    }

    public function test_bank_numbers_and_dates_are_read_as_written(): void
    {
        foreach (['1,234,567.89' => 1234567.89, '1 234 567,89' => 1234567.89, '1.234.567,89' => 1234567.89, '(1,200.00)' => -1200.0, '1200-' => -1200.0, '12,5' => 12.5, '1,234' => 1234.0, '−500 ₮' => -500.0, '' => null, 'Нийт' => null] as $text => $number) {
            $this->assertSame($number, BankStatementImport::number($text), $text);
        }
        foreach (['2026.12.14' => '2026-12-14 00:00:00', '14.12.2026 09:05' => '2026-12-14 09:05:00', '2026/12/14 09:05:07' => '2026-12-14 09:05:07', '20261214' => '2026-12-14 00:00:00', '31.02.2026' => null, 'Огноо' => null] as $text => $date) {
            $this->assertSame($date, BankStatementImport::date($text), $text);
        }
        $this->assertSame('2026-12-14 12:00:00', BankStatementImport::date(46370.5));
    }

    public function test_bank_connected_accounts_take_no_files(): void
    {
        $this->khan();
        $this->fakeKhan();
        Banks::readAll();

        $this->post('/api/bank/import/preview', ['file' => $this->statementCsv(), 'account_id' => DB::table('bank_accounts')->value('id')])->assertUnprocessable();
    }
}
