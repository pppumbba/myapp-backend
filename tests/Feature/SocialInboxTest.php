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

/** Facebook and Instagram messages through Meta's webhook into the messenger; Meta's answers are made up. */
class SocialInboxTest extends TestCase
{
    use RefreshDatabase;

    private User $agent;

    private User $other;

    private array $settings;

    protected function setUp(): void
    {
        parent::setUp();
        Customer::create(['code' => 'shop', 'name' => 'Shop', 'schema_name' => 'cust_shop']);
        $admin = User::factory()->admin()->create();
        $this->agent = User::factory()->create(['name' => 'Agent']);
        $this->other = User::factory()->create();
        $role = Role::create(['code' => 'inbox', 'name' => 'Inbox']);
        $this->agent->roles()->attach($role->id);
        Http::fake([
            'graph.facebook.com/*/me/messages' => Http::response(['recipient_id' => '555', 'message_id' => 'm_sent_1']),
            'graph.facebook.com/*/me?*' => Http::response(['id' => '100', 'name' => 'Test Shop']),
            'graph.facebook.com/*/100?*' => Http::response(['instagram_business_account' => ['id' => '200'], 'id' => '100']),
            'graph.facebook.com/*/555?*' => Http::response(['first_name' => 'Bold', 'last_name' => 'Bat', 'profile_pic' => 'https://cdn.example/p.jpg']),
            'graph.facebook.com/*/777?*' => Http::response(['name' => 'Saraa', 'username' => 'saraa.mn']),
        ]);
        Sanctum::actingAs($admin);
        $this->settings = $this->postJson('/api/integrations', ['provider' => 'meta_messaging', 'settings' => ['page_id' => '100', 'instagram_id' => '200', 'role_id' => (string) $role->id], 'secrets' => ['page_token' => 'ptok', 'app_secret' => 'shh']])
            ->assertCreated()->json('settings');
    }

    private function hook(array $payload, ?string $secret = 'shh')
    {
        $body = json_encode($payload);
        $path = '/api/social/webhook/shop/'.$this->settings['verify_token'];

        return $this->call('POST', $path, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, (string) $secret)], $body);
    }

    private function message(string $object, string $from, string $to, string $mid, string $text, bool $echo = false): array
    {
        return ['object' => $object, 'entry' => [['id' => $to, 'time' => 1, 'messaging' => [[
            'sender' => ['id' => $from], 'recipient' => ['id' => $to], 'timestamp' => now()->getTimestampMs(),
            'message' => ['mid' => $mid, 'text' => $text] + ($echo ? ['is_echo' => true] : []),
        ]]]]];
    }

    public function test_meta_checks_the_address_with_the_verify_token(): void
    {
        $this->assertMatchesRegularExpression('#/api/social/webhook/[a-z0-9-]+/'.$this->settings['verify_token'].'$#', $this->settings['webhook_url']);
        $base = '/api/social/webhook/shop/'.$this->settings['verify_token'];
        $this->get($base.'?hub.mode=subscribe&hub.verify_token='.$this->settings['verify_token'].'&hub.challenge=12345')->assertOk()->assertSee('12345');
        $this->get($base.'?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=1')->assertForbidden();
        $this->get('/api/social/webhook/nobody/'.$this->settings['verify_token'].'?hub.mode=subscribe&hub.verify_token='.$this->settings['verify_token'])->assertForbidden();
    }

    public function test_a_persons_messages_become_one_chat_for_the_role_and_replies_go_through_meta(): void
    {
        $this->hook($this->message('page', '555', '100', 'm_1', 'Hello, is the sofa in stock?'))->assertOk()->assertSee('EVENT_RECEIVED');
        $this->hook($this->message('page', '555', '100', 'm_1', 'Hello, is the sofa in stock?'))->assertOk();
        $this->hook($this->message('page', '555', '100', 'm_2', 'And the price?'))->assertOk();

        $chat = Chat::where('type', 'social')->sole();
        $this->assertSame('Bold Bat', $chat->name);
        $this->assertSame(2, $chat->messages()->count());
        $this->assertTrue($chat->hasMember($this->agent));
        $this->assertFalse($chat->hasMember($this->other));

        Sanctum::actingAs($this->agent);
        $this->getJson('/api/chats/poll')->assertOk()->assertJsonPath('unread', 2)->assertJsonPath('chats.0.name', 'Bold Bat')
            ->assertJsonPath('chats.0.social.platform', 'facebook')->assertJsonPath('chats.0.social.picture', 'https://cdn.example/p.jpg')
            ->assertJsonPath('chats.0.last.user_name', 'Bold Bat');
        $this->assertNotNull($this->getJson('/api/chats/poll')->json('chats.0.social.reply_until'));

        $this->postJson("/api/chats/{$chat->id}/messages", ['body' => 'Yes, 1 left.'])->assertCreated()->assertJsonPath('data.social.mid', 'm_sent_1');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/me/messages') && $r['recipient'] === ['id' => '555'] && $r['message'] === ['text' => 'Yes, 1 left.']
            && $r['messaging_type'] === 'RESPONSE' && $r->hasHeader('Authorization', 'Bearer ptok'));

        // Our reply's echo is not added again; a reply from Meta's own inbox is.
        $this->hook($this->message('page', '100', '555', 'm_sent_1', 'Yes, 1 left.', echo: true))->assertOk();
        $this->hook($this->message('page', '100', '555', 'm_3', 'Sent from Business Suite', echo: true))->assertOk();
        $this->assertSame(4, $chat->messages()->count());
        $this->assertSame('page', $chat->messages()->latest('id')->first()->data['social']['side']);
    }

    public function test_instagram_messages_are_their_own_chat_and_the_24_hours_are_kept(): void
    {
        $this->hook($this->message('instagram', '777', '200', 'ig_1', 'Hi!'))->assertOk();
        $chat = Chat::where('type', 'social')->sole();
        $this->assertSame('Saraa', $chat->name);
        $this->assertSame('instagram', DB::table('social_contacts')->value('platform'));

        $this->travel(25)->hours();
        Sanctum::actingAs($this->agent);
        $this->getJson('/api/chats/poll')->assertJsonPath('chats.0.social.reply_until', null);
        $this->postJson("/api/chats/{$chat->id}/messages", ['body' => 'Sorry for the wait'])->assertUnprocessable()
            ->assertJsonPath('message', 'It has been more than 24 hours since Saraa last wrote. Meta lets you answer when they write again.');
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/me/messages'));
    }

    public function test_unsigned_calls_are_refused_and_wrong_settings_too(): void
    {
        $this->hook($this->message('page', '555', '100', 'm_x', 'fake'), secret: 'guess')->assertForbidden();
        $this->assertSame(0, DB::table('chat_messages')->count());

        $this->postJson('/api/integrations', ['provider' => 'meta_messaging', 'settings' => ['page_id' => 'abc', 'role_id' => '999'], 'secrets' => ['page_token' => 'x', 'app_secret' => 'y']])
            ->assertUnprocessable()->assertJsonValidationErrors(['settings.page_id', 'settings.role_id']);

        $id = DB::table('integrations')->where('provider', 'meta_messaging')->value('id');
        $this->postJson("/api/integrations/{$id}/test")->assertOk()->assertJsonPath('message', 'Connected to Test Shop. Messages will arrive once the webhook is set up in your Meta app.');
    }
}
