<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\ChatPosts;
use App\Support\Integrations\WebhookChat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Discord, Teams, Google Chat and Mattermost webhooks; the services' answers are made up. */
class ChatWebhooksTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Sanctum::actingAs(User::factory()->admin()->create());
        Http::fake([
            'discord.com/*' => Http::response(['id' => '1234567890']),
            'chat.googleapis.com/*' => Http::response(['name' => 'spaces/AAA/messages/BBB']),
            '*.logic.azure.com/*' => Http::response('', 202),
            'chat.example.com/*' => Http::response('ok'),
        ]);
    }

    private function add(string $provider, string $url): int
    {
        return $this->postJson('/api/integrations', ['provider' => $provider, 'name' => $provider, 'secrets' => ['webhook_url' => $url]])->assertCreated()->json('id');
    }

    public function test_each_service_gets_its_own_message_shape_through_the_outbox(): void
    {
        $discord = $this->add('discord', 'https://discord.com/api/webhooks/1/abc');
        $teams = $this->add('microsoft_teams', 'https://prod-01.westus.logic.azure.com:443/workflows/x/triggers/manual/paths/invoke?sig=s');
        $google = $this->add('google_chat', 'https://chat.googleapis.com/v1/spaces/AAA/messages?key=k&token=t');
        $mattermost = $this->add('mattermost', 'https://chat.example.com/hooks/xyz');
        foreach ([$discord, $teams, $google, $mattermost] as $id) {
            ChatPosts::queue('Order PO-1 approved @everyone', $id);
        }
        ChatPosts::sendQueued();

        $this->assertSame(4, DB::table('chat_posts')->where('status', 'sent')->count());
        $this->assertSame('1234567890', DB::table('chat_posts')->where('integration_id', $discord)->value('provider_id'));
        $this->assertSame('spaces/AAA/messages/BBB', DB::table('chat_posts')->where('integration_id', $google)->value('provider_id'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'discord.com/api/webhooks/1/abc?wait=true') && $r['content'] === 'Order PO-1 approved @everyone' && $r['allowed_mentions'] === ['parse' => []]);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'logic.azure.com') && $r['attachments'][0]['content']['body'][0]['text'] === 'Order PO-1 approved @everyone');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'chat.googleapis.com') && $r['text'] === 'Order PO-1 approved @everyone');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'chat.example.com/hooks/xyz') && $r['text'] === 'Order PO-1 approved @everyone');
    }

    public function test_long_messages_go_in_parts_and_wrong_addresses_are_refused(): void
    {
        $id = $this->add('discord', 'https://discord.com/api/webhooks/1/abc');
        $this->postJson("/api/integrations/{$id}/test")->assertOk();
        ChatPosts::queue(str_repeat("line of text\n", 300), $id);
        ChatPosts::sendQueued();
        Http::assertSentCount(3);
        $this->assertTrue(collect(WebhookChat::parts(str_repeat("line of text\n", 300), 2000))->every(fn ($p) => mb_strlen($p) <= 2000));

        $this->postJson('/api/integrations', ['provider' => 'discord', 'secrets' => ['webhook_url' => 'https://evil.example/api/webhooks/1']])->assertUnprocessable()->assertJsonValidationErrors('secrets.webhook_url');
        $this->postJson('/api/integrations', ['provider' => 'microsoft_teams', 'secrets' => ['webhook_url' => 'http://prod.logic.azure.com/x']])->assertUnprocessable();
        $this->postJson('/api/integrations', ['provider' => 'google_chat', 'secrets' => ['webhook_url' => 'https://chat.googleapis.com/other']])->assertUnprocessable();
        $this->postJson('/api/integrations', ['provider' => 'mattermost', 'secrets' => ['webhook_url' => 'https://chat.example.com/api/v4']])->assertUnprocessable();
    }
}
