<?php

namespace Tests\Feature;

use App\Models\Meta;
use App\Models\MetaParam;
use App\Models\User;
use App\Models\UserIntegration;
use App\Support\AiKey;
use App\Support\Assistant\AssistantTools;
use Database\Seeders\ProcurementDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AssistantTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ProcurementDemoSeeder::class);
    }

    private function metaId(string $code): int
    {
        return Meta::where('code', $code)->value('id');
    }

    /** @return array<string, mixed> */
    private function tool(User $user, string $name, array $input = []): array
    {
        return json_decode((new AssistantTools($user))->run($name, $input), true);
    }

    public function test_chat_says_when_no_api_key_is_set(): void
    {
        config(['services.anthropic.key' => null]);
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->postJson('/api/assistant/chat', ['messages' => [['role' => 'user', 'content' => 'Open procurement']]])
            ->assertStatus(503)
            ->assertJsonFragment(['message' => 'The AI assistant is not set up yet: add an AI API key under Profile → AI assistant.']);
    }

    public function test_access_offers_the_assistant_only_when_its_api_key_is_set(): void
    {
        Sanctum::actingAs(User::factory()->create());

        config(['services.anthropic.key' => null]);
        $this->getJson('/api/user/access')->assertOk()->assertJsonPath('assistant', false);

        config(['services.anthropic.key' => 'sk-ant-test']);
        $this->getJson('/api/user/access')->assertOk()->assertJsonPath('assistant', true);
    }

    public function test_the_assistant_uses_the_users_own_key_then_the_companys_then_the_platforms(): void
    {
        config(['services.anthropic.key' => 'sk-ant-platform']);
        $admin = User::factory()->admin()->create();
        $user = User::factory()->create();
        Http::fake(['api.anthropic.com/v1/models*' => Http::response(['data' => []])]);
        $this->assertSame('platform', AiKey::for($user)->source);

        Sanctum::actingAs($admin);
        $company = $this->postJson('/api/integrations', ['provider' => 'claude', 'secrets' => ['api_key' => 'sk-ant-company']])->assertCreated()->json('id');
        $this->postJson("/api/integrations/{$company}/test")->assertOk();
        $this->assertSame(['company', 'sk-ant-company'], [AiKey::for($user)->source, AiKey::for($user)->key]);

        Sanctum::actingAs($user);
        $this->putJson('/api/user/ai', ['provider' => 'claude', 'api_key' => ' sk-ant-mine-1234 '])->assertOk()
            ->assertJsonPath('mine.last4', '1234')->assertJsonPath('uses.source', 'user')->assertJsonMissingPath('mine.api_key');
        $this->assertSame('sk-ant-mine-1234', AiKey::for($user)->key);
        $this->assertSame('company', AiKey::for($admin)->source);
        $this->assertStringNotContainsString('sk-ant-mine', json_encode(UserIntegration::first()));

        $this->deleteJson('/api/user/ai')->assertNoContent();
        $this->getJson('/api/user/ai')->assertOk()->assertJsonPath('mine', null)->assertJsonPath('uses.source', 'company');

        Sanctum::actingAs($admin);
        $this->putJson("/api/integrations/{$company}", ['is_active' => false])->assertOk();
        config(['services.anthropic.key' => null]);
        $this->assertNull(AiKey::for($user));
        Sanctum::actingAs($user);
        $this->getJson('/api/user/access')->assertOk()->assertJsonPath('assistant', false);
    }

    public function test_a_key_claude_refuses_is_not_kept(): void
    {
        Sanctum::actingAs(User::factory()->create());
        Http::fake(['api.anthropic.com/*' => Http::response(['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'invalid x-api-key']], 401)]);

        $this->putJson('/api/user/ai', ['provider' => 'claude', 'api_key' => 'sk-ant-wrong'])->assertUnprocessable()
            ->assertJsonPath('errors.api_key.0', 'Claude: invalid x-api-key');
        $this->assertSame(0, UserIntegration::count());
    }

    public function test_the_assistant_runs_its_tools_on_an_openai_compatible_server(): void
    {
        config(['services.anthropic.key' => null]);
        $user = User::factory()->admin()->create();
        Sanctum::actingAs($user);
        Http::fake([
            '8.8.8.8/v1/models' => Http::response(['data' => [['id' => 'demo-model']]]),
            '8.8.8.8/v1/chat/completions' => Http::sequence()
                ->push(['choices' => [['finish_reason' => 'tool_calls', 'message' => ['role' => 'assistant', 'content' => null, 'tool_calls' => [
                    ['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'list_apps', 'arguments' => '{}']],
                ]]]]])
                ->push(['choices' => [['finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => 'You have the Procurement app.']]]]),
        ]);

        $this->putJson('/api/user/ai', ['provider' => 'openai_compatible', 'base_url' => 'https://8.8.8.8/v1/', 'api_key' => 'sk-demo-5678', 'model' => 'demo-model'])
            ->assertOk()->assertJsonPath('uses.provider', 'openai_compatible')->assertJsonPath('mine.base_url', 'https://8.8.8.8/v1');

        $this->postJson('/api/assistant/chat', ['messages' => [['role' => 'user', 'content' => 'Which apps do I have?']]])
            ->assertOk()->assertJsonPath('reply', 'You have the Procurement app.');

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/chat/completions') && $r['model'] === 'demo-model'
            && $r['messages'][0]['role'] === 'system' && $r['tools'][0]['type'] === 'function' && $r->hasHeader('Authorization', 'Bearer sk-demo-5678'));
        // The tool's result went back with the call's id.
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/chat/completions') && count($r['messages']) === 4
            && $r['messages'][3]['role'] === 'tool' && $r['messages'][3]['tool_call_id'] === 'call_1' && str_contains($r['messages'][3]['content'], 'Procurement'));
    }

    public function test_an_openai_compatible_server_that_refuses_the_key_says_where_to_fix_it(): void
    {
        $user = User::factory()->create();
        UserIntegration::create(['user_id' => $user->id, 'provider' => 'openai_compatible', 'settings' => ['base_url' => 'https://8.8.8.8/v1', 'model' => 'm'], 'secrets' => ['api_key' => 'sk-old']]);
        Sanctum::actingAs($user);
        Http::fake(['8.8.8.8/*' => Http::response(['error' => ['message' => 'Incorrect API key provided']], 401)]);

        $this->postJson('/api/assistant/chat', ['messages' => [['role' => 'user', 'content' => 'Hi']]])
            ->assertStatus(503)->assertJsonPath('message', 'The AI refused your API key. Change it under Profile → AI assistant.');
        $this->assertSame('AI: Incorrect API key provided', UserIntegration::first()->last_error);
    }

    public function test_a_personal_ai_server_must_be_public_https(): void
    {
        Sanctum::actingAs(User::factory()->create());
        Http::fake();

        foreach (['http://8.8.8.8/v1', 'https://127.0.0.1:11434/v1', 'https://10.0.0.5/v1', 'https://169.254.169.254/v1'] as $address) {
            $this->putJson('/api/user/ai', ['provider' => 'openai_compatible', 'base_url' => $address, 'api_key' => 'x', 'model' => 'm'])
                ->assertUnprocessable()->assertJsonValidationErrors('base_url');
        }
        Http::assertNothingSent();
    }

    public function test_chat_needs_the_users_message_last(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->postJson('/api/assistant/chat', ['messages' => [['role' => 'assistant', 'content' => 'Hi']]])->assertStatus(422);
        $this->postJson('/api/assistant/chat', ['messages' => []])->assertStatus(422);
    }

    public function test_tools_read_only_what_the_user_may_see(): void
    {
        $grid = $this->metaId('proc_items_grid');
        $app = $this->metaId('proc_app');
        $outsider = User::factory()->create();
        $admin = User::factory()->admin()->create();

        // Metas with no permission rows are for admins only.
        $this->assertNotContains($app, array_column($this->tool($outsider, 'list_apps'), 'app_id'));
        $this->assertArrayHasKey('error', $this->tool($outsider, 'list_screens', ['app_id' => $app]));
        $this->assertArrayHasKey('error', $this->tool($outsider, 'describe_data', ['meta_id' => $grid]));
        $this->assertArrayHasKey('error', $this->tool($outsider, 'query_data', ['meta_id' => $grid, 'search' => '', 'filters' => [], 'sort' => '', 'descending' => false, 'page' => 1, 'per_page' => 5]));

        $this->assertContains($app, array_column($this->tool($admin, 'list_apps'), 'app_id'));
        $this->assertContains($this->metaId('proc_orders_grid'), array_column($this->tool($admin, 'list_screens', ['app_id' => $app]), 'meta_id'));
        $fields = array_column($this->tool($admin, 'describe_data', ['meta_id' => $grid])['fields'], 'field');
        $this->assertNotEmpty($fields);

        $page = $this->tool($admin, 'query_data', ['meta_id' => $grid, 'search' => '', 'filters' => [], 'sort' => '', 'descending' => false, 'page' => 1, 'per_page' => 5]);
        $this->assertGreaterThan(0, $page['total']);
        $this->assertLessThanOrEqual(5, count($page['rows']));
    }

    public function test_prepared_changes_are_requests_the_api_accepts(): void
    {
        $admin = User::factory()->admin()->create();
        Sanctum::actingAs($admin);
        $grid = $this->metaId('proc_items_grid');
        $described = $this->tool($admin, 'describe_data', ['meta_id' => $grid]);
        $form = $described['forms']['add'];
        $this->assertSame($form, $described['forms']['edit']);
        // The form says which fields it needs.
        $required = collect($this->tool($admin, 'describe_data', ['meta_id' => $form])['fields'])->where('required', true)->pluck('field')->all();
        $this->assertContains('code', $required);

        // A new record: confirming sends the prepared request, as the user, to the usual endpoint.
        $tools = new AssistantTools($admin);
        $values = collect(['name' => 'Assistant pens', 'unit' => 'box', 'unit_price' => '12.5', 'code' => 'AI-PENS'])
            ->only(array_merge($required, ['name', 'unit_price']))->map(fn ($v, $k) => ['field' => $k, 'value' => $v])->values()->all();
        $tools->run('propose_create', ['form_meta_id' => $form, 'values' => $values, 'detail_lines' => [], 'summary' => 'Adds pens.']);
        $card = $tools->actions[0];
        $this->assertSame(['change', 'POST', "/metas/{$form}/data"], [$card['type'], $card['method'], $card['path']]);
        $id = $this->postJson("/api{$card['path']}", $card['body'])->assertCreated()->json('id');

        // A change: only the changed field is given; the others keep their values.
        $tools = new AssistantTools($admin);
        $tools->run('propose_update', ['form_meta_id' => $form, 'record_id' => $id, 'values' => [['field' => 'unit_price', 'value' => '15']], 'summary' => 'Raises the price.']);
        $card = $tools->actions[0];
        $this->assertSame('PUT', $card['method']);
        $this->assertSame('Assistant pens', $card['body']['name']);
        $this->putJson("/api{$card['path']}", $card['body'])->assertOk();
        $this->assertEquals(15, $this->getJson("/api/metas/{$form}/data/{$id}")->json('unit_price'));
    }

    public function test_status_moves_are_prepared_only_when_allowed(): void
    {
        $admin = User::factory()->admin()->create();
        Sanctum::actingAs($admin);
        $grid = $this->metaId('proc_orders_grid');
        $workflow = $this->tool($admin, 'describe_data', ['meta_id' => $grid])['workflow_id'];
        $this->assertSame($this->metaId('proc_order_workflow'), $workflow);

        $order = $this->tool($admin, 'query_data', ['meta_id' => $grid, 'search' => '', 'filters' => [], 'sort' => '', 'descending' => false, 'page' => 1, 'per_page' => 50])['rows'];
        // The first order that can move somewhere now.
        foreach ($order as $row) {
            $state = $this->tool($admin, 'get_status', ['workflow_id' => $workflow, 'record_id' => $row['id'], 'grid_id' => $grid]);
            $move = collect($state['transitions'])->firstWhere('allowed', true);
            if ($move) {
                break;
            }
        }
        $this->assertNotNull($move ?? null, 'The demo has an order that can move.');

        $tools = new AssistantTools($admin);
        $tools->run('propose_status_change', ['workflow_id' => $workflow, 'record_id' => $row['id'], 'transition_id' => $move['transition_id'], 'grid_id' => $grid, 'summary' => 'Moves it on.']);
        $card = $tools->actions[0];
        $this->assertSame("/workflows/{$workflow}/records/{$row['id']}/move", $card['path']);
        $this->postJson("/api{$card['path']}", $card['body'])->assertOk();

        // A move that doesn't leave the record's status now is refused, and nothing is offered.
        $tools = new AssistantTools($admin);
        $this->assertStringContainsString('error', $tools->run('propose_status_change', ['workflow_id' => $workflow, 'record_id' => $row['id'], 'transition_id' => $move['transition_id'], 'grid_id' => $grid, 'summary' => 'Again.']));
        $this->assertSame([], $tools->actions);
    }

    public function test_changes_are_prepared_only_with_the_users_permission(): void
    {
        $outsider = User::factory()->create();
        $form = $this->metaId('proc_item_form');

        $tools = new AssistantTools($outsider);
        $this->assertStringContainsString('error', $tools->run('propose_create', ['form_meta_id' => $form, 'values' => [['field' => 'name', 'value' => 'X']], 'detail_lines' => [], 'summary' => 'x']));
        $this->assertStringContainsString('error', $tools->run('propose_delete', ['form_meta_id' => $form, 'record_id' => 1, 'summary' => 'x']));
        $this->assertSame([], $tools->actions);
    }

    public function test_buttons_are_offered_only_where_the_user_may_go(): void
    {
        $app = $this->metaId('proc_app');
        $grid = $this->metaId('proc_items_grid');
        $screen = MetaParam::where('main_meta_id', $app)->where('ref_meta_id', $this->metaId('proc_orders_grid'))->value('id');
        $admin = User::factory()->admin()->create();
        $outsider = User::factory()->create();

        $tools = new AssistantTools($admin);
        $tools->run('open_screen', ['app_id' => $app, 'screen_id' => $screen]);
        $tools->run('open_meta_editor', ['meta_id' => $grid]);
        $this->assertSame(["/run/{$app}?screen={$screen}", "/metas/{$grid}"], array_column($tools->actions, 'href'));

        $tools = new AssistantTools($outsider);
        $this->assertStringContainsString('error', $tools->run('open_meta_editor', ['meta_id' => $grid]));
        $this->assertStringContainsString('error', $tools->run('open_app', ['app_id' => $app]));
        $this->assertSame([], $tools->actions);
    }
}
