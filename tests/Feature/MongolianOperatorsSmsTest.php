<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Integrations\MongolianOperators;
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

    public function test_each_number_goes_through_its_own_operator(): void
    {
        $this->postJson('/api/integrations', ['provider' => 'sms_mn',
            'settings' => ['mobicom_url' => 'http://203.0.113.10', 'mobicom_service' => 'shop', 'mobicom_from' => '132020', 'skytel_from' => '141414'],
            'secrets' => ['unitel_key' => 'ukey', 'mobicom_username' => 'muser', 'skytel_id' => 'sid'],
        ])->assertCreated();

        $unitel = $this->queue('+976 8811 2233', 'Сайн байна уу');
        $mobicom = $this->queue('99112233', 'Hello');
        $skytel = $this->queue('91112233', str_repeat('Захиалга ', 25));
        $gmobile = $this->queue('98112233', 'Hi');
        $abroad = $this->queue('+44 7700 900123', 'Hi');
        Sms::sendQueued();

        Http::assertSent(fn (Request $r) => $r->url() === 'https://pn.unitel.mn/api/message/send/sms?enc=ukey' && $r['to'] === '88112233' && $r['message'] === 'Сайн байна уу');
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'http://203.0.113.10/smsmt/mt?') && $r['servicename'] === 'shop' && $r['username'] === 'muser' && $r['from'] === '132020' && $r['to'] === '99112233' && $r['msg'] === 'Hello');
        // Cyrillic to Skytel goes to its unicode address, in pieces of at most 160 characters.
        $parts = collect(Http::recorded())->map(fn ($pair) => $pair[0])->filter(fn (Request $r) => str_contains($r->url(), 'smsgw.skytel.mn/SMSGW-war/unicode'));
        $this->assertCount(2, $parts);
        $this->assertTrue($parts->every(fn (Request $r) => mb_strlen($r['text']) <= 160 && $r['id'] === 'sid' && $r['src'] === '141414' && $r['dest'] === '91112233'));

        $status = fn (int $id) => DB::table('sms_messages')->where('id', $id)->value('status');
        $this->assertSame(['sent', 'sent', 'sent'], [$status($unitel), $status($mobicom), $status($skytel)]);
        $this->assertNotSame('sent', $status($gmobile));
        $this->assertStringContainsString('no G-Mobile contract', DB::table('sms_messages')->where('id', $gmobile)->value('error'));
        $this->assertStringContainsString('not a Mongolian phone number', DB::table('sms_messages')->where('id', $abroad)->value('error'));
    }

    public function test_an_operators_refusal_is_explained_and_half_filled_operators_are_refused(): void
    {
        $this->postJson('/api/integrations', ['provider' => 'sms_mn', 'settings' => ['skytel_from' => '141414'], 'secrets' => ['skytel_id' => 'sid']])->assertCreated();
        $this->skytelAnswer = 'ERROR: 202 Not authenticated';
        $id = $this->queue('96112233', 'Hi');
        Sms::sendQueued();
        $this->assertStringContainsString('Allowed IP List', DB::table('sms_messages')->where('id', $id)->value('error'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'smsgw.skytel.mn/SMSGW-war/pushsms'));

        $this->postJson('/api/integrations', ['provider' => 'sms_mn', 'settings' => ['mobicom_url' => 'http://203.0.113.10']])
            ->assertUnprocessable()->assertJsonValidationErrors(['secrets.mobicom_username', 'settings.mobicom_service', 'settings.mobicom_from']);
        $this->postJson('/api/integrations', ['provider' => 'sms_mn', 'settings' => []])->assertUnprocessable()->assertJsonValidationErrors(['secrets.unitel_key']);
    }

    public function test_ondo_numbers_go_through_the_address_filled_in(): void
    {
        Http::fake(['sms.ondo.example/*' => Http::response('{"result":"OK"}')]);
        $this->postJson('/api/integrations', ['provider' => 'sms_mn',
            'settings' => ['ondo_url' => 'https://sms.ondo.example/send', 'ondo_method' => 'POST', 'ondo_body' => '{"to": "{to}", "text": "{text}", "from": "{from}"}', 'ondo_from' => '1515', 'ondo_ok' => 'ok'],
            'secrets' => ['ondo_headers' => '{"X-Key": "o-1"}'],
        ])->assertCreated();

        $id = $this->queue('+976 6612 3456', 'Сайн уу "найз"');
        Sms::sendQueued();

        $this->assertSame('sent', DB::table('sms_messages')->where('id', $id)->value('status'));
        Http::assertSent(fn (Request $r) => $r->url() === 'https://sms.ondo.example/send' && $r->hasHeader('X-Key', 'o-1')
            && $r->data() === ['to' => '66123456', 'text' => 'Сайн уу "найз"', 'from' => '1515']);
        $this->postJson('/api/integrations', ['provider' => 'sms_mn', 'settings' => ['ondo_url' => 'https://sms.ondo.example/send'], 'secrets' => ['ondo_headers' => 'nope']])
            ->assertUnprocessable()->assertJsonValidationErrors(['secrets.ondo_headers']);
    }

    public function test_numbers_are_routed_by_the_numbering_plan(): void
    {
        $this->assertSame('unitel', MongolianOperators::operator(MongolianOperators::local('+976 8611 0000')));
        $this->assertSame('mobicom', MongolianOperators::operator(MongolianOperators::local('00976-95110000')));
        $this->assertSame('mobicom', MongolianOperators::operator('55500000'));
        $this->assertSame('unitel', MongolianOperators::operator('55499999'));
        $this->assertSame('skytel', MongolianOperators::operator('69600001'));
        $this->assertSame('gmobile', MongolianOperators::operator('98812345'));
        $this->assertSame('ondo', MongolianOperators::operator('60000001'));
        $this->assertSame('ondo', MongolianOperators::operator('81815555'));
        $this->assertNull(MongolianOperators::operator('60550000'));
    }
}
