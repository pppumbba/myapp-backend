<?php

namespace Tests\Feature;

use App\Jobs\SendNotificationEmail;
use App\Models\Integration;
use App\Models\Meta;
use App\Models\User;
use App\Models\UserNotification;
use App\Support\ChatPosts;
use App\Support\Sms;
use ArrayObject;
use Database\Seeders\ProcurementDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class IntegrationsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create();
        Sanctum::actingAs($this->admin);
    }

    private function telegram(array $extra = []): int
    {
        return $this->postJson('/api/integrations', $extra + [
            'provider' => 'telegram', 'settings' => ['chat' => '@shop'], 'secrets' => ['bot_token' => '123:SECRET'],
        ])->assertCreated()->json('id');
    }

    public function test_admins_add_an_integration_whose_secrets_never_come_back(): void
    {
        $id = $this->telegram();

        $listed = $this->getJson('/api/integrations')->assertOk();
        $this->assertContains('telegram', array_column($listed->json('providers'), 'key'));
        $this->assertSame(['chat' => '@shop'], $listed->json('integrations.0.settings'));
        $this->assertSame(['bot_token' => true], $listed->json('integrations.0.secrets_set'));
        $this->assertStringNotContainsString('SECRET', $listed->getContent());
        $this->assertStringNotContainsString('SECRET', (string) DB::table('integrations')->where('id', $id)->value('secrets'));

        // An empty secret keeps the stored one.
        $this->putJson("/api/integrations/{$id}", ['settings' => ['chat' => '@other'], 'secrets' => ['bot_token' => '']])->assertOk();
        $this->assertSame('123:SECRET', Integration::find($id)->secret('bot_token'));
        $this->assertSame('@other', Integration::find($id)->setting('chat'));
    }

    public function test_required_fields_and_unknown_providers_are_refused(): void
    {
        $this->postJson('/api/integrations', ['provider' => 'telegram', 'settings' => ['chat' => '@shop']])
            ->assertUnprocessable()->assertJsonValidationErrors('secrets.bot_token');
        $this->postJson('/api/integrations', ['provider' => 'carrier_pigeon'])->assertUnprocessable()->assertJsonValidationErrors('provider');
        $this->postJson('/api/integrations', ['provider' => 'sms_http', 'settings' => ['url' => 'https://g.test', 'method' => 'PUT']])
            ->assertUnprocessable()->assertJsonValidationErrors('settings.method');
    }

    public function test_only_admins_see_or_change_integrations(): void
    {
        $id = $this->telegram();
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/integrations')->assertForbidden();
        $this->putJson("/api/integrations/{$id}", ['is_active' => false])->assertForbidden();
        $this->postJson("/api/integrations/{$id}/test")->assertForbidden();
    }

    public function test_a_test_posts_for_real_and_keeps_a_failure_as_the_last_error(): void
    {
        $id = $this->telegram();
        Http::fake(['api.telegram.org/*' => Http::sequence()
            ->push(['ok' => true, 'result' => ['message_id' => 7]])
            ->push(['ok' => false, 'description' => 'Bad Request: chat not found'], 400)]);

        $this->postJson("/api/integrations/{$id}/test")->assertOk()->assertJsonPath('integration.last_error', null);
        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.telegram.org/bot123:SECRET/sendMessage' && $r['chat_id'] === '@shop');
        $this->assertNotNull(Integration::find($id)->last_used_at);

        $this->postJson("/api/integrations/{$id}/test", ['to' => '@nowhere'])->assertUnprocessable()
            ->assertJsonPath('message', 'Telegram: Bad Request: chat not found')
            ->assertJsonPath('integration.last_error', 'Telegram: Bad Request: chat not found');
    }

    public function test_texts_go_through_the_company_gateway_while_it_is_switched_on(): void
    {
        config(['sms.driver' => 'log']);
        $id = $this->postJson('/api/integrations', [
            'provider' => 'sms_http', 'settings' => ['url' => 'https://own-gateway.test/send?to={to}', 'from' => 'Shop', 'id_path' => 'id'],
            'secrets' => ['headers' => '{"X-Key":"k-1"}'],
        ])->assertCreated()->json('id');
        Http::fake(['own-gateway.test/*' => Http::response(['id' => 'm-9'])]);
        $queue = fn () => DB::table('sms_messages')->insertGetId(['to_number' => '+97699112233', 'body' => 'Hi', 'status' => 'queued', 'created_at' => now(), 'updated_at' => now()]);

        $first = $queue();
        Sms::sendQueued();
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://own-gateway.test/send?to=') && $r->hasHeader('X-Key', 'k-1'));
        $this->assertSame(['sent', "sms_http#{$id}", 'm-9'], array_values((array) DB::table('sms_messages')->where('id', $first)->first(['status', 'provider', 'provider_id'])));

        // Switched off: the platform's gateway again.
        $this->putJson("/api/integrations/{$id}", ['is_active' => false])->assertOk();
        $second = $queue();
        Sms::sendQueued();
        $this->assertSame('log', DB::table('sms_messages')->where('id', $second)->value('provider'));
    }

    public function test_notification_emails_go_out_from_the_company_sender(): void
    {
        $built = new ArrayObject;
        $this->app->extend('mail.manager', fn (MailManager $manager, $app) => new class($app, $built) extends MailManager
        {
            public function __construct($app, private ArrayObject $built)
            {
                parent::__construct($app);
            }

            /** Keeps the settings it was given, and sends into memory instead of to a server. */
            public function build($config)
            {
                $this->built[] = $config;

                return parent::build(['transport' => 'array']);
            }
        });
        $this->postJson('/api/integrations', [
            'provider' => 'email_smtp', 'settings' => ['host' => 'smtp.shop.test', 'port' => '465', 'username' => 'bot', 'from_address' => 'hello@shop.test', 'from_name' => 'Shop'],
            'secrets' => ['password' => 'pw'],
        ])->assertCreated();
        $reader = User::factory()->create(['email' => 'reader@example.com']);
        $row = UserNotification::create(['user_id' => $reader->id, 'type' => 'info', 'title' => 'Order shipped', 'body' => 'On its way']);
        $row->forceFill(['email_status' => 'queued'])->save();

        (new SendNotificationEmail([$row->id]))->handle();

        $this->assertSame('sent', $row->fresh()->email_status);
        $this->assertSame(['smtp.shop.test', 465, 'bot', 'pw'], [$built[0]['host'], $built[0]['port'], $built[0]['username'], $built[0]['password']]);
    }

    public function test_queued_chat_posts_go_out_and_a_failing_one_is_tried_again_then_failed(): void
    {
        config(['integrations.chat_tries' => 2]);
        $id = $this->telegram();
        Http::fake(['api.telegram.org/*' => Http::sequence()
            ->push(['ok' => true, 'result' => ['message_id' => 11]])
            ->push(['ok' => false, 'description' => 'Forbidden: bot was kicked'], 403)
            ->push(['ok' => false, 'description' => 'Forbidden: bot was kicked'], 403)]);
        $sent = ChatPosts::queue('Stock is low', null, null, 'test');
        $this->assertSame(['sent' => 1, 'failed' => 0, 'retry' => 0], ChatPosts::sendQueued());
        $this->assertSame(['sent', "telegram#{$id}", '11'], array_values((array) DB::table('chat_posts')->where('id', $sent)->first(['status', 'provider', 'provider_id'])));
        Http::assertSent(fn (Request $r) => $r['chat_id'] === '@shop' && $r['text'] === 'Stock is low');

        $failing = ChatPosts::queue('Again', $id, '@elsewhere');
        $this->assertSame(1, ChatPosts::sendQueued()['retry']);
        $this->assertSame(1, ChatPosts::sendQueued()['failed']);
        $row = DB::table('chat_posts')->find($failing);
        $this->assertSame(['failed', 'Telegram: Forbidden: bot was kicked'], [$row->status, $row->error]);
        $this->assertSame('Telegram: Forbidden: bot was kicked', Integration::find($id)->last_error);
    }

    public function test_a_chat_post_with_nothing_to_post_through_fails_at_once(): void
    {
        $id = ChatPosts::queue('Hello');

        $this->assertSame(1, ChatPosts::sendQueued()['failed']);
        $this->assertSame('There is no chat integration to post through.', DB::table('chat_posts')->where('id', $id)->value('error'));
    }

    public function test_a_notification_set_to_post_queues_one_chat_post_but_a_test_does_not(): void
    {
        $this->seed(ProcurementDemoSeeder::class);
        User::factory()->admin()->create();
        $integration = $this->telegram();
        $rule = Meta::where('code', 'proc_notify_new_request')->first();
        $rule->update(['json_config' => [...$rule->json_config, 'post' => ['integration_id' => $integration, 'chat' => '@buyers']]]);

        $this->postJson('/api/metas/'.Meta::where('code', 'proc_request_form')->value('id').'/data', [
            'request_no' => 'PR-C-1', 'title' => 'Desks', 'item_id' => DB::table('proc_items')->value('id'), 'quantity' => 2, 'status' => 'draft',
        ])->assertCreated();

        $post = DB::table('chat_posts')->sole();
        $this->assertSame([$integration, '@buyers', 'queued', "notification:{$rule->id}"], [(int) $post->integration_id, $post->chat, $post->status, $post->source]);
        $this->assertStringStartsWith('New request PR-C-1: Desks', $post->text);

        $this->postJson("/api/metas/{$rule->id}/notification/send", ['test' => true])->assertOk();
        $this->assertSame(1, DB::table('chat_posts')->count());
    }

    public function test_builders_see_the_chat_integrations_by_name_only(): void
    {
        $id = $this->telegram(['name' => 'Shop group']);
        $this->postJson('/api/integrations', ['provider' => 'slack', 'is_active' => false, 'secrets' => ['webhook_url' => 'https://hooks.slack.com/services/x']])->assertCreated();

        $this->getJson('/api/integrations/chats')->assertOk()->assertExactJson([['id' => $id, 'name' => 'Shop group', 'provider' => 'telegram']]);
        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/integrations/chats')->assertForbidden();
    }
}
