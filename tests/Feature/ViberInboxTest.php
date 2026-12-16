<?php

namespace Tests\Feature;

use App\Models\Chat;
use App\Models\Customer;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** A Viber bot's messages in the messenger; Viber's answers are made up, shaped as its REST bot API shows. */
class ViberInboxTest extends TestCase
{
    use RefreshDatabase;

    private User $agent;

    private array $settings;

    /** What send_message answers: 0 sent, 6 the person unsubscribed. */
    private int $sendStatus = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Customer::create(['code' => 'shop', 'name' => 'Shop', 'schema_name' => 'cust_shop']);
        $this->agent = User::factory()->create(['name' => 'Agent']);
        $role = Role::create(['code' => 'inbox', 'name' => 'Inbox']);
        $this->agent->roles()->attach($role->id);
        Http::fake([
            'chatapi.viber.com/pa/get_account_info' => Http::response(['status' => 0, 'status_message' => 'ok', 'name' => 'Shop Bot']),
            'chatapi.viber.com/pa/set_webhook' => Http::response(['status' => 0, 'status_message' => 'ok']),
            'chatapi.viber.com/pa/send_message' => fn () => Http::response($this->sendStatus === 0 ? ['status' => 0, 'status_message' => 'ok', 'message_token' => 5098034272017990000] : ['status' => 6, 'status_message' => 'notSubscribed']),
        ]);
        Sanctum::actingAs(User::factory()->admin()->create());
        $this->settings = $this->postJson('/api/integrations', ['provider' => 'viber', 'settings' => ['bot_name' => 'Shop', 'role_id' => (string) $role->id], 'secrets' => ['auth_token' => 'vtok']])
            ->assertCreated()->json('settings');
    }

    private function hook(array $payload, string $token = 'vtok')
    {
        $body = json_encode($payload);

        return $this->call('POST', '/api/social/webhook/shop/'.$this->settings['verify_token'], [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_VIBER_CONTENT_SIGNATURE' => hash_hmac('sha256', $body, $token)], $body);
    }

    private function message(string $token, string $text): array
    {
        return ['event' => 'message', 'timestamp' => now()->getTimestampMs(), 'message_token' => $token,
            'sender' => ['id' => '01234567890A=', 'name' => 'Tuya', 'avatar' => 'https://media.viber.example/a.jpg', 'country' => 'MN'],
            'message' => ['type' => 'text', 'text' => $text]];
    }

    public function test_a_viber_persons_messages_become_a_chat_and_replies_go_through_the_bot(): void
    {
        // Viber checks the address once with a signed webhook event: answered, nothing added.
        $this->hook(['event' => 'webhook', 'timestamp' => 1, 'message_token' => 1])->assertOk();
        $this->hook($this->message('111', 'Сайн байна уу, захиалга өгөх гэсэн юм'))->assertOk();
        $this->hook($this->message('111', 'Сайн байна уу, захиалга өгөх гэсэн юм'))->assertOk();
        $this->hook(['event' => 'message', 'timestamp' => now()->getTimestampMs(), 'message_token' => '112', 'sender' => ['id' => '01234567890A=', 'name' => 'Tuya'],
            'message' => ['type' => 'picture', 'media' => 'https://media.viber.example/p.jpg']])->assertOk();

        $chat = Chat::where('type', 'social')->sole();
        $this->assertSame('Tuya', $chat->name);
        $this->assertSame(['Сайн байна уу, захиалга өгөх гэсэн юм', '[Image]'], $chat->messages()->orderBy('id')->pluck('body')->all());

        Sanctum::actingAs($this->agent);
        $this->getJson('/api/chats/poll')->assertJsonPath('chats.0.social.platform', 'viber')->assertJsonPath('chats.0.social.can_reply', true)
            ->assertJsonPath('chats.0.social.picture', 'https://media.viber.example/a.jpg');
        $this->postJson("/api/chats/{$chat->id}/messages", ['body' => 'Тийм ээ, юу авах вэ?'])->assertCreated()->assertJsonPath('data.social.mid', 'viber:5098034272017990000');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/send_message') && $r['receiver'] === '01234567890A=' && $r['text'] === 'Тийм ээ, юу авах вэ?'
            && $r['sender'] === ['name' => 'Shop'] && $r->hasHeader('X-Viber-Auth-Token', 'vtok'));

        // Days later the bot may still write (Viber bills it); an unsubscribed person can't be reached.
        $this->travel(3)->days();
        $this->getJson('/api/chats/poll')->assertJsonPath('chats.0.social.can_reply', true)->assertJsonPath('chats.0.social.reply_until', null);
        $this->sendStatus = 6;
        $this->postJson("/api/chats/{$chat->id}/messages", ['body' => 'Hello?'])->assertUnprocessable()
            ->assertJsonPath('message', 'This person has unsubscribed from your Viber bot, so Viber delivers nothing to them.');
    }

    public function test_calls_not_signed_with_the_bot_token_are_refused_and_check_sets_the_webhook(): void
    {
        $this->hook($this->message('999', 'fake'), token: 'guess')->assertForbidden();
        $this->assertSame(0, DB::table('chat_messages')->count());

        // The test server answers on http, which Viber refuses for webhooks.
        $id = DB::table('integrations')->where('provider', 'viber')->value('id');
        $this->postJson("/api/integrations/{$id}/test")->assertUnprocessable();
        DB::table('integrations')->where('id', $id)->update(['settings' => json_encode([...$this->settings, 'webhook_url' => 'https://api.example.com/api/social/webhook/shop/'.$this->settings['verify_token']])]);
        $this->postJson("/api/integrations/{$id}/test")->assertOk()->assertJsonPath('message', 'Connected to the bot Shop Bot, and its webhook now points here.');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/set_webhook') && $r['url'] === 'https://api.example.com/api/social/webhook/shop/'.$this->settings['verify_token']);

        $this->postJson('/api/integrations', ['provider' => 'viber', 'settings' => ['bot_name' => str_repeat('x', 29), 'role_id' => '999'], 'secrets' => ['auth_token' => 'v']])
            ->assertUnprocessable()->assertJsonValidationErrors(['settings.bot_name', 'settings.role_id']);
    }
}
