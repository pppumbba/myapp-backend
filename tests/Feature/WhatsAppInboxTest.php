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

/** A WhatsApp Business number's messages in the messenger; Meta's answers are made up, shaped as the Cloud API shows. */
class WhatsAppInboxTest extends TestCase
{
    use RefreshDatabase;

    private User $agent;

    private array $settings;

    protected function setUp(): void
    {
        parent::setUp();
        Customer::create(['code' => 'shop', 'name' => 'Shop', 'schema_name' => 'cust_shop']);
        $this->agent = User::factory()->create(['name' => 'Agent']);
        $role = Role::create(['code' => 'inbox', 'name' => 'Inbox']);
        $this->agent->roles()->attach($role->id);
        Http::fake([
            'graph.facebook.com/*/300/messages' => Http::response(['messaging_product' => 'whatsapp', 'contacts' => [['input' => '97699112233', 'wa_id' => '97699112233']], 'messages' => [['id' => 'wamid.SENT1']]]),
            'graph.facebook.com/*/300?*' => Http::response(['display_phone_number' => '+976 7700 0000', 'verified_name' => 'Test Shop', 'id' => '300']),
        ]);
        Sanctum::actingAs(User::factory()->admin()->create());
        $this->settings = $this->postJson('/api/integrations', ['provider' => 'whatsapp', 'settings' => ['phone_number_id' => '300', 'role_id' => (string) $role->id], 'secrets' => ['access_token' => 'wtok', 'app_secret' => 'shh']])
            ->assertCreated()->json('settings');
    }

    private function hook(array $messages, string $secret = 'shh', string $number = '300')
    {
        $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => 'WABA', 'changes' => [['field' => 'messages', 'value' => [
            'messaging_product' => 'whatsapp', 'metadata' => ['display_phone_number' => '97677000000', 'phone_number_id' => $number],
            'contacts' => [['profile' => ['name' => 'Bat'], 'wa_id' => '97699112233']], 'messages' => $messages,
        ]]]]]]);

        return $this->call('POST', '/api/social/webhook/shop/'.$this->settings['verify_token'], [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, $secret)], $body);
    }

    private function text(string $id, string $body): array
    {
        return ['from' => '97699112233', 'id' => $id, 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => $body]];
    }

    public function test_messages_to_the_number_become_a_chat_and_replies_go_out_within_24_hours(): void
    {
        $this->get('/api/social/webhook/shop/'.$this->settings['verify_token'].'?hub.mode=subscribe&hub.verify_token='.$this->settings['verify_token'].'&hub.challenge=77')->assertOk()->assertSee('77');
        $this->hook([$this->text('wamid.1', 'Is the shop open on Sunday?')])->assertOk();
        $this->hook([$this->text('wamid.1', 'Is the shop open on Sunday?')])->assertOk();
        $this->hook([['from' => '97699112233', 'id' => 'wamid.2', 'timestamp' => (string) now()->timestamp, 'type' => 'image', 'image' => ['id' => 'media1', 'caption' => 'This one']]])->assertOk();
        // Another number of the same app is not this connection's.
        $this->hook([$this->text('wamid.3', 'Not for us')], number: '999')->assertOk();

        $chat = Chat::where('type', 'social')->sole();
        $this->assertSame('Bat', $chat->name);
        $this->assertSame(['Is the shop open on Sunday?', 'This one'], $chat->messages()->orderBy('id')->pluck('body')->all());

        Sanctum::actingAs($this->agent);
        $this->getJson('/api/chats/poll')->assertJsonPath('chats.0.social.platform', 'whatsapp')->assertJsonPath('chats.0.social.username', '+97699112233')
            ->assertJsonPath('chats.0.social.can_reply', true);
        $this->postJson("/api/chats/{$chat->id}/messages", ['body' => 'Yes, 10 to 6.'])->assertCreated()->assertJsonPath('data.social.mid', 'wamid.SENT1');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/300/messages') && $r['to'] === '97699112233' && $r['text'] === ['body' => 'Yes, 10 to 6.', 'preview_url' => false]
            && $r['messaging_product'] === 'whatsapp' && $r->hasHeader('Authorization', 'Bearer wtok'));

        $this->travel(25)->hours();
        $this->getJson('/api/chats/poll')->assertJsonPath('chats.0.social.can_reply', false);
        $this->postJson("/api/chats/{$chat->id}/messages", ['body' => 'Hello?'])->assertUnprocessable();
    }

    public function test_unsigned_calls_are_refused_and_check_reads_the_number(): void
    {
        $this->hook([$this->text('wamid.x', 'fake')], secret: 'guess')->assertForbidden();
        $this->assertSame(0, DB::table('chat_messages')->count());

        $id = DB::table('integrations')->where('provider', 'whatsapp')->value('id');
        $this->postJson("/api/integrations/{$id}/test")->assertOk()->assertJsonPath('message', 'Connected to Test Shop (+976 7700 0000). Messages will arrive once the webhook is set up in your Meta app.');
        $this->postJson('/api/integrations', ['provider' => 'whatsapp', 'settings' => ['phone_number_id' => '+976', 'role_id' => '999'], 'secrets' => ['access_token' => 'x', 'app_secret' => 'y']])
            ->assertUnprocessable()->assertJsonValidationErrors(['settings.phone_number_id', 'settings.role_id']);
    }
}
