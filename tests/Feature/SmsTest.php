<?php

namespace Tests\Feature;

use App\Support\Sms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SmsTest extends TestCase
{
    use RefreshDatabase;

    private function queue(array $values = []): int
    {
        return DB::table('sms_messages')->insertGetId($values + [
            'to_number' => '+15550202', 'body' => 'See you tomorrow at 10:00', 'status' => 'queued', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_queued_messages_go_out_through_the_log_driver(): void
    {
        config(['sms.driver' => 'log']);
        $id = $this->queue();

        $this->assertSame(['sent' => 1, 'failed' => 0, 'retry' => 0, 'expired' => 0], Sms::sendQueued());

        $row = DB::table('sms_messages')->find($id);
        $this->assertSame('sent', $row->status);
        $this->assertStringStartsWith('log-', $row->provider_id);
        $this->assertNotNull($row->sent_at);
        $this->assertSame(['sent' => 0, 'failed' => 0, 'retry' => 0, 'expired' => 0], Sms::sendQueued());
    }

    public function test_the_http_driver_fills_in_the_url_and_body_and_reads_the_id(): void
    {
        config(['sms.driver' => 'http', 'sms.from' => 'Salon', 'sms.http' => [
            'url' => 'https://gateway.test/send?to={to}', 'method' => 'POST', 'body' => '{"text":"{text}","from":"{from}"}',
            'headers' => '{"X-Key":"secret"}', 'id_path' => 'data.id',
        ]]);
        Http::fake(['gateway.test/*' => Http::response(['data' => ['id' => 'g-42']])]);
        $id = $this->queue(['body' => 'Say "hi" & bye']);

        Sms::sendQueued();

        Http::assertSent(fn (Request $r) => $r->url() === 'https://gateway.test/send?to=%2B15550202'
            && $r->hasHeader('X-Key', 'secret')
            && $r->data() === ['text' => 'Say "hi" & bye', 'from' => 'Salon']);
        $this->assertSame('g-42', DB::table('sms_messages')->where('id', $id)->value('provider_id'));
    }

    public function test_a_refused_message_is_tried_again_then_marked_failed(): void
    {
        config(['sms.driver' => 'http', 'sms.tries' => 2, 'sms.http' => ['url' => 'https://gateway.test/send', 'method' => 'POST']]);
        Http::fake(['gateway.test/*' => Http::response('no credit', 402)]);
        $id = $this->queue();

        $this->assertSame(1, Sms::sendQueued()['retry']);
        $this->assertSame('queued', DB::table('sms_messages')->where('id', $id)->value('status'));
        $this->assertSame(1, Sms::sendQueued()['failed']);

        $row = DB::table('sms_messages')->find($id);
        $this->assertSame('failed', $row->status);
        $this->assertSame(2, (int) $row->attempts);
        $this->assertStringContainsString('402', $row->error);
    }

    public function test_a_message_past_its_send_before_expires_and_a_bad_number_fails(): void
    {
        config(['sms.driver' => 'log', 'sms.tries' => 1]);
        $late = $this->queue(['send_before' => now()->subMinute()]);
        $bad = $this->queue(['to_number' => 'call me']);

        $this->assertSame(['sent' => 0, 'failed' => 1, 'retry' => 0, 'expired' => 1], Sms::sendQueued());
        $this->assertSame('expired', DB::table('sms_messages')->where('id', $late)->value('status'));
        $this->assertStringContainsString('not a phone number', DB::table('sms_messages')->where('id', $bad)->value('error'));
    }
}
