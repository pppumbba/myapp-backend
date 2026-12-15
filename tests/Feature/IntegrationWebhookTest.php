<?php

namespace Tests\Feature;

use App\Jobs\DeliverWebhook;
use App\Models\ApiWebhook;
use App\Models\CustomerUser;
use App\Models\Meta;
use App\Models\User;
use App\Support\ApiClients;
use App\Support\Webhooks;
use Database\Seeders\ProcurementDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class IntegrationWebhookTest extends TestCase
{
    use RefreshDatabase;

    /** A public address written as an IP, so no name has to be looked up. */
    private const URL = 'https://93.184.215.14/hooks/maintenance';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->seed(ProcurementDemoSeeder::class);
        $this->admin = User::factory()->admin()->create();
        CustomerUser::firstOrCreate(['customer_id' => $this->testCustomer->id, 'user_id' => $this->admin->id]);
    }

    private function metaId(string $code): int
    {
        return Meta::where('code', $code)->value('id');
    }

    private function key(): string
    {
        return ApiClients::create($this->admin, $this->testCustomer, 'Test app', [
            ['meta_id' => $this->metaId('proc_item_form'), 'write' => true],
            ['meta_id' => $this->metaId('proc_suppliers_grid'), 'read' => true],
        ])['plain_text'];
    }

    public function test_a_key_subscribes_and_gets_a_secret_once(): void
    {
        $key = $this->key();

        $made = $this->withToken($key)->postJson('/api/v1/webhooks', [
            'url' => self::URL, 'events' => ['record.created', 'record.updated'], 'resources' => ['proc_item_form'],
        ])->assertCreated()
            ->assertJsonPath('resources', ['proc_item_form'])
            ->json();

        $this->assertStringStartsWith('whsec_', $made['secret']);
        Queue::assertPushed(DeliverWebhook::class, fn (DeliverWebhook $job) => $job->payload['event'] === 'ping');

        $this->withToken($key)->getJson('/api/v1/webhooks')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonMissingPath('data.0.secret');
    }

    public function test_private_and_plain_http_addresses_are_refused(): void
    {
        $key = $this->key();
        foreach (['http://93.184.215.14/hook', 'https://127.0.0.1/hook', 'https://10.0.0.5/hook', 'https://169.254.169.254/latest', 'https://localhost/hook', 'https://user:pw@93.184.215.14/'] as $url) {
            $this->withToken($key)->postJson('/api/v1/webhooks', ['url' => $url, 'events' => ['record.created'], 'resources' => ['proc_item_form']])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['url']);
        }
    }

    public function test_only_resources_the_key_reads_can_be_watched(): void
    {
        $this->withToken($this->key())->postJson('/api/v1/webhooks', ['url' => self::URL, 'events' => ['record.created'], 'resources' => ['proc_items_grid']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['resources']);
    }

    public function test_a_change_made_in_the_app_is_sent_with_the_record(): void
    {
        $key = $this->key();
        $hook = $this->withToken($key)->postJson('/api/v1/webhooks', ['url' => self::URL, 'events' => ['record.created', 'record.deleted'], 'resources' => ['proc_item_form']])->json('id');
        Queue::fake();

        // Someone saves through the app's own form.
        Sanctum::actingAs($this->admin);
        $form = $this->metaId('proc_item_form');
        $id = $this->postJson("/api/metas/{$form}/data", ['code' => 'WH-1', 'name' => 'Pump seal', 'unit' => 'pcs', 'unit_price' => 10])->assertCreated()->json('id');

        Queue::assertPushed(DeliverWebhook::class, fn (DeliverWebhook $job) => $job->webhookId === $hook
            && $job->payload['event'] === 'record.created'
            && $job->payload['resource'] === 'proc_item_form'
            && $job->payload['record_id'] === $id
            && $job->payload['data']['name'] === 'Pump seal');

        $this->putJson("/api/metas/{$form}/data/{$id}", ['code' => 'WH-1', 'name' => 'Changed', 'unit' => 'pcs', 'unit_price' => 10])->assertOk();
        Queue::assertNotPushed(DeliverWebhook::class, fn (DeliverWebhook $job) => $job->payload['event'] === 'record.updated');

        $this->deleteJson("/api/metas/{$form}/data/{$id}")->assertNoContent();
        Queue::assertPushed(DeliverWebhook::class, fn (DeliverWebhook $job) => $job->payload['event'] === 'record.deleted' && ! isset($job->payload['data']));
    }

    public function test_a_delivery_is_signed_with_the_webhooks_secret(): void
    {
        $key = $this->key();
        $made = $this->withToken($key)->postJson('/api/v1/webhooks', ['url' => self::URL, 'events' => ['record.created'], 'resources' => ['proc_item_form']])->json();
        Http::fake(['*' => Http::response('', 204)]);

        (new DeliverWebhook($made['id'], ['id' => 'abc', 'event' => 'record.created', 'record_id' => 1]))->handle();

        Http::assertSent(function (HttpRequest $request) use ($made) {
            preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', $request->header('X-Webhook-Signature')[0], $m);

            return $request->url() === self::URL
                && $request->header('X-Webhook-Event')[0] === 'record.created'
                && hash_equals(hash_hmac('sha256', $m[1].'.'.$request->body(), $made['secret']), $m[2]);
        });
        $this->assertNotNull(ApiWebhook::find($made['id'])->last_delivered_at);
    }

    public function test_a_webhook_that_keeps_failing_is_switched_off(): void
    {
        config(['api.webhooks.disable_after' => 2]);
        $made = $this->withToken($this->key())->postJson('/api/v1/webhooks', ['url' => self::URL, 'events' => ['record.created'], 'resources' => ['proc_item_form']])->json();
        Http::fake(['*' => Http::response('nope', 500)]);

        foreach ([1, 2] as $try) {
            try {
                (new DeliverWebhook($made['id'], ['id' => "try-{$try}", 'event' => 'record.created']))->handle();
                $this->fail('A failed delivery should throw, so the queue tries again.');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('HTTP 500', $e->getMessage());
            }
        }

        $hook = ApiWebhook::find($made['id']);
        $this->assertFalse($hook->is_active);
        $this->assertSame(2, $hook->failure_count);
    }

    public function test_revoking_a_key_removes_its_webhooks(): void
    {
        $key = $this->key();
        $made = $this->withToken($key)->postJson('/api/v1/webhooks', ['url' => self::URL, 'events' => ['record.created'], 'resources' => ['proc_item_form']])->json();
        $tokenId = ApiWebhook::find($made['id'])->token_id;

        Sanctum::actingAs($this->admin);
        $this->deleteJson("/api/api-clients/{$tokenId}")->assertNoContent();

        $this->assertNull(ApiWebhook::find($made['id']));
    }

    public function test_a_key_manages_only_its_own_webhooks(): void
    {
        $mine = $this->withToken($this->key())->postJson('/api/v1/webhooks', ['url' => self::URL, 'events' => ['record.created'], 'resources' => ['proc_item_form']])->json('id');
        $other = $this->key();
        $this->app['auth']->forgetGuards();

        $this->withToken($other)->deleteJson("/api/v1/webhooks/{$mine}")->assertNotFound();
        $this->assertNotNull(ApiWebhook::find($mine));
    }

    public function test_safe_addresses_are_public_https_only(): void
    {
        $this->assertTrue(Webhooks::isSafeUrl(self::URL));
        $this->assertFalse(Webhooks::isSafeUrl('https://[::1]/hook'));
        $this->assertFalse(Webhooks::isSafeUrl('https://192.168.1.10/hook'));
        $this->assertFalse(Webhooks::isSafeUrl('ftp://93.184.215.14/hook'));
        $this->assertFalse(Webhooks::isSafeUrl('not a url'));
    }
}
