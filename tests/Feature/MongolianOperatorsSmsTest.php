<?php

namespace Tests\Feature;

use App\Models\Integration;
use App\Models\User;
use App\Support\Integrations\MongolianOperator;
use App\Support\Sms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Texts through the Mongolian operators' own gateways; their answers are made up in the shapes their manuals describe. */
class MongolianOperatorsSmsTest extends TestCase
{
    use RefreshDatabase;

    private string $skytelAnswer = 'OK';

    protected function setUp(): void
    {
        parent::setUp();
        Sanctum::actingAs(User::factory()->admin()->create());
        Http::fake([
            'pn.unitel.mn/*' => Http::response(['status' => 'ok']),
            '203.0.113.10/*' => Http::response('Sent'),
            'smsgw.skytel.mn/*' => fn () => Http::response($this->skytelAnswer),
            'sms-special.gmobile.mn/*' => Http::response('0: Accepted for delivery'),
        ]);
    }

    private function queue(string $to, string $body): int
    {
        return DB::table('sms_messages')->insertGetId(['to_number' => $to, 'body' => $body, 'status' => 'queued', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_each_number_goes_through_its_own_operators_connection(): void
    {
        $this->postJson('/api/integrations', ['provider' => 'sms_unitel', 'secrets' => ['api_key' => 'ukey']])->assertCreated();
        $this->postJson('/api/integrations', ['provider' => 'sms_mobicom', 'settings' => ['url' => 'http://203.0.113.10/', 'service' => 'shop', 'from' => '132020'], 'secrets' => ['username' => 'muser']])->assertCreated();
        $this->postJson('/api/integrations', ['provider' => 'sms_skytel', 'settings' => ['from' => '141414'], 'secrets' => ['registration_id' => 'sid']])->assertCreated();

        $unitel = $this->queue('+976 8811 2233', 'Сайн байна уу');
        $mobicom = $this->queue('99112233', 'Hello');
        $skytel = $this->queue('91112233', str_repeat('Захиалга ', 25));
        $gmobile = $this->queue('98112233', 'Hi');
        Sms::sendQueued();

        Http::assertSent(fn (Request $r) => $r->url() === 'https://pn.unitel.mn/api/message/send/sms?enc=ukey' && $r['to'] === '88112233' && $r['message'] === 'Сайн байна уу');
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'http://203.0.113.10/smsmt/mt?') && $r['servicename'] === 'shop' && $r['username'] === 'muser' && $r['from'] === '132020' && $r['to'] === '99112233' && $r['msg'] === 'Hello');
        // Cyrillic to Skytel goes to its unicode address, in pieces of at most 160 characters.
        $parts = collect(Http::recorded())->map(fn ($pair) => $pair[0])->filter(fn (Request $r) => str_contains($r->url(), 'smsgw.skytel.mn/SMSGW-war/unicode'));
        $this->assertCount(2, $parts);
        $this->assertTrue($parts->every(fn (Request $r) => mb_strlen($r['text']) <= 160 && $r['id'] === 'sid' && $r['src'] === '141414' && $r['dest'] === '91112233'));

        $row = fn (int $id) => DB::table('sms_messages')->find($id);
        $this->assertSame(['sent', 'sent', 'sent'], [$row($unitel)->status, $row($mobicom)->status, $row($skytel)->status]);
        $this->assertStringStartsWith('sms_mobicom#', $row($mobicom)->provider);
        // No G-Mobile connection: the platform's gateway (log in tests) takes it.
        $this->assertSame('sent', $row($gmobile)->status);
        $this->assertSame('log', $row($gmobile)->provider);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'gmobile'));
    }

    public function test_a_number_of_another_operator_goes_to_the_general_gateway_and_an_operator_refuses_others(): void
    {
        Http::fake(['sms.example.test/*' => Http::response('OK')]);
        $this->postJson('/api/integrations', ['provider' => 'sms_mobicom', 'settings' => ['url' => 'http://203.0.113.10', 'service' => 'shop', 'from' => '132020'], 'secrets' => ['username' => 'muser']])->assertCreated();
        $this->postJson('/api/integrations', ['provider' => 'sms_http', 'settings' => ['url' => 'https://sms.example.test/send?to={to}&text={text}', 'method' => 'GET']])->assertCreated();

        $id = $this->queue('88112233', 'Hi');
        Sms::sendQueued();
        $this->assertStringStartsWith('sms_http#', DB::table('sms_messages')->where('id', $id)->value('provider'));
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '203.0.113.10'));

        $mobicom = Integration::where('provider', 'sms_mobicom')->first();
        $this->postJson("/api/integrations/{$mobicom->id}/test", ['to' => '88112233'])->assertUnprocessable()->assertJsonPath('message', fn (string $m) => str_contains($m, 'Mobicom delivers only to its own'));
    }

    public function test_an_operators_refusal_is_explained_and_its_fields_are_required(): void
    {
        $this->postJson('/api/integrations', ['provider' => 'sms_skytel', 'settings' => ['from' => '141414'], 'secrets' => ['registration_id' => 'sid']])->assertCreated();
        $this->skytelAnswer = 'ERROR: 202 Not authenticated';
        $id = $this->queue('96112233', 'Hi');
        Sms::sendQueued();
        $this->assertStringContainsString('Allowed IP List', DB::table('sms_messages')->where('id', $id)->value('error'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'smsgw.skytel.mn/SMSGW-war/pushsms'));

        $this->postJson('/api/integrations', ['provider' => 'sms_mobicom', 'settings' => ['url' => 'http://203.0.113.10']])
            ->assertUnprocessable()->assertJsonValidationErrors(['secrets.username', 'settings.service', 'settings.from']);
        $this->postJson('/api/integrations', ['provider' => 'sms_unitel', 'settings' => []])->assertUnprocessable()->assertJsonValidationErrors(['secrets.api_key']);
        $this->postJson('/api/integrations', ['provider' => 'sms_gmobile', 'settings' => ['username' => 'g', 'from' => '1'], 'secrets' => ['password' => 'p']])->assertCreated();
    }

    public function test_ondo_numbers_go_through_the_address_filled_in(): void
    {
        Http::fake(['sms.ondo.example/*' => Http::response('{"result":"OK"}')]);
        $this->postJson('/api/integrations', ['provider' => 'sms_ondo',
            'settings' => ['url' => 'https://sms.ondo.example/send', 'method' => 'POST', 'body' => '{"to": "{to}", "text": "{text}", "from": "{from}"}', 'from' => '1515', 'ok' => 'ok'],
            'secrets' => ['headers' => '{"X-Key": "o-1"}'],
        ])->assertCreated();

        $id = $this->queue('+976 6612 3456', 'Сайн уу "найз"');
        Sms::sendQueued();

        $this->assertSame('sent', DB::table('sms_messages')->where('id', $id)->value('status'));
        Http::assertSent(fn (Request $r) => $r->url() === 'https://sms.ondo.example/send' && $r->hasHeader('X-Key', 'o-1')
            && $r->data() === ['to' => '66123456', 'text' => 'Сайн уу "найз"', 'from' => '1515']);
        $this->postJson('/api/integrations', ['provider' => 'sms_ondo', 'settings' => ['url' => 'https://sms.ondo.example/send'], 'secrets' => ['headers' => 'nope']])
            ->assertUnprocessable()->assertJsonValidationErrors(['secrets.headers']);
    }

    public function test_numbers_are_routed_by_the_numbering_plan(): void
    {
        $this->assertSame('unitel', MongolianOperator::operatorOf(MongolianOperator::local('+976 8611 0000')));
        $this->assertSame('mobicom', MongolianOperator::operatorOf(MongolianOperator::local('00976-95110000')));
        $this->assertSame('mobicom', MongolianOperator::operatorOf('55500000'));
        $this->assertSame('unitel', MongolianOperator::operatorOf('55499999'));
        $this->assertSame('skytel', MongolianOperator::operatorOf('69600001'));
        $this->assertSame('gmobile', MongolianOperator::operatorOf('98812345'));
        $this->assertSame('ondo', MongolianOperator::operatorOf('60000001'));
        $this->assertSame('ondo', MongolianOperator::operatorOf('81815555'));
        $this->assertNull(MongolianOperator::operatorOf('60550000'));
        $this->assertNull(MongolianOperator::operatorOfAny('+44 7700 900123'));
    }
}
