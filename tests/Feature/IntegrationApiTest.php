<?php

namespace Tests\Feature;

use App\Models\CustomerUser;
use App\Models\Meta;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Support\ApiClients;
use App\Support\Customers;
use Database\Seeders\EamDemoSeeder;
use Database\Seeders\ProcurementDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class IntegrationApiTest extends TestCase
{
    use RefreshDatabase;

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

    /** @param  list<array{meta_id: int, read?: bool, write?: bool}>  $scopes */
    private function key(array $scopes, ?User $user = null): string
    {
        return ApiClients::create($user ?? $this->admin, $this->testCustomer, 'Test app', $scopes)['plain_text'];
    }

    public function test_a_key_sees_only_the_resources_its_scopes_name(): void
    {
        $key = $this->key([['meta_id' => $this->metaId('proc_items_grid'), 'read' => true]]);

        $this->withToken($key)->getJson('/api/v1/resources')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'proc_items_grid')
            ->assertJsonPath('data.0.can_write', false);

        $this->withToken($key)->getJson('/api/v1/resources/proc_items_grid')
            ->assertOk()
            ->assertJsonPath('fields.0.name', fn ($name) => is_string($name));

        $this->withToken($key)->getJson('/api/v1/resources/proc_suppliers_grid')->assertNotFound();
        $this->withToken($key)->getJson('/api/v1/resources/proc_suppliers_grid/records')->assertNotFound();
    }

    public function test_a_key_lists_and_reads_records_in_pages(): void
    {
        $key = $this->key([['meta_id' => $this->metaId('proc_suppliers_grid'), 'read' => true]]);

        $page = $this->withToken($key)->getJson('/api/v1/resources/proc_suppliers_grid/records?per_page=2')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 5)
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('meta.last_page', 3);

        $id = $page->json('data.0.id');
        $this->withToken($key)->getJson("/api/v1/resources/proc_suppliers_grid/records/{$id}")
            ->assertOk()
            ->assertJsonPath('id', $id);

        $this->withToken($key)->getJson('/api/v1/resources/proc_suppliers_grid/records?search=Northwind')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.name', 'Northwind Electronics');
    }

    public function test_a_page_holds_at_most_the_api_maximum(): void
    {
        config(['api.max_per_page' => 3]);
        $key = $this->key([['meta_id' => $this->metaId('proc_suppliers_grid'), 'read' => true]]);

        $this->withToken($key)->getJson('/api/v1/resources/proc_suppliers_grid/records?per_page=500')
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('meta.per_page', 3);
    }

    public function test_a_key_with_write_scope_adds_changes_and_deletes_records(): void
    {
        $key = $this->key([['meta_id' => $this->metaId('proc_item_form'), 'write' => true]]);

        $id = $this->withToken($key)->postJson('/api/v1/resources/proc_item_form/records', [
            'code' => 'API-001', 'name' => 'From another app', 'unit' => 'box', 'unit_price' => 1500,
        ])->assertCreated()->json('id');

        $this->withToken($key)->patchJson("/api/v1/resources/proc_item_form/records/{$id}", ['name' => 'Renamed'])
            ->assertOk()
            ->assertJsonPath('name', 'Renamed')
            ->assertJsonPath('code', 'API-001');

        $this->withToken($key)->deleteJson("/api/v1/resources/proc_item_form/records/{$id}")->assertNoContent();
        $this->assertDatabaseMissing('proc_items', ['id' => $id]);
    }

    public function test_writes_are_validated_like_the_form(): void
    {
        $key = $this->key([['meta_id' => $this->metaId('proc_request_form'), 'write' => true]]);

        $this->withToken($key)->postJson('/api/v1/resources/proc_request_form/records', ['request_no' => 'PR-2026-001', 'quantity' => 0])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['request_no', 'title', 'quantity']);
    }

    public function test_a_read_only_key_cannot_change_records(): void
    {
        $key = $this->key([['meta_id' => $this->metaId('proc_item_form'), 'read' => true]]);

        $this->withToken($key)->postJson('/api/v1/resources/proc_item_form/records', ['code' => 'X', 'name' => 'X', 'unit' => 'box', 'unit_price' => 1])
            ->assertForbidden();
        $this->assertDatabaseMissing('proc_items', ['code' => 'X']);
    }

    public function test_the_keys_user_permissions_still_apply(): void
    {
        $member = User::factory()->create();
        CustomerUser::firstOrCreate(['customer_id' => $this->testCustomer->id, 'user_id' => $member->id]);
        $key = $this->key([['meta_id' => $this->metaId('proc_suppliers_grid'), 'read' => true]], $member);

        // The key names the grid, but its user has no role that may view it.
        $this->withToken($key)->getJson('/api/v1/resources')->assertOk()->assertJsonCount(0, 'data');
        $this->withToken($key)->getJson('/api/v1/resources/proc_suppliers_grid/records')->assertNotFound();
    }

    public function test_a_key_stops_when_its_user_leaves_the_customer(): void
    {
        $key = $this->key([['meta_id' => $this->metaId('proc_suppliers_grid'), 'read' => true]]);
        CustomerUser::where('user_id', $this->admin->id)->delete();

        $this->withToken($key)->getJson('/api/v1/resources')->assertForbidden();
    }

    public function test_login_tokens_and_api_keys_stay_on_their_own_routes(): void
    {
        $login = Customers::bindToken($this->admin, $this->testCustomer);
        $this->withToken($login)->getJson('/api/v1/resources')
            ->assertForbidden()
            ->assertJsonPath('message', 'Use an API key for this API.');
        // Each real request starts signed out; the test keeps the guard's user between requests.
        $this->app['auth']->forgetGuards();

        $key = $this->key([['meta_id' => $this->metaId('proc_suppliers_grid'), 'read' => true]]);
        $grid = $this->metaId('proc_suppliers_grid');
        // Not the app's own routes, signed-in or public: the key's scopes would not apply there.
        $this->withToken($key)->getJson('/api/metas')->assertForbidden();
        $this->withToken($key)->getJson("/api/metas/{$grid}/data")->assertForbidden();
        $this->withToken($key)->postJson('/api/api-clients', ['name' => 'More', 'scopes' => [['meta_id' => $grid, 'read' => true]]])->assertForbidden();
    }

    public function test_requests_without_a_key_are_unauthenticated(): void
    {
        $this->getJson('/api/v1/resources')->assertUnauthorized();
    }

    public function test_each_key_is_rate_limited(): void
    {
        config(['api.rate_limit' => 2]);
        $key = $this->key([['meta_id' => $this->metaId('proc_suppliers_grid'), 'read' => true]]);

        $this->withToken($key)->getJson('/api/v1/resources')->assertOk()->assertHeader('X-RateLimit-Limit', 2);
        $this->withToken($key)->getJson('/api/v1/resources')->assertOk();
        $this->withToken($key)->getJson('/api/v1/resources')->assertTooManyRequests();
    }

    public function test_the_openapi_document_describes_the_keys_resources(): void
    {
        $key = $this->key([
            ['meta_id' => $this->metaId('proc_suppliers_grid'), 'read' => true],
            ['meta_id' => $this->metaId('proc_item_form'), 'write' => true],
        ]);

        $doc = $this->withToken($key)->getJson('/api/v1/openapi.json')
            ->assertOk()
            ->assertJsonPath('openapi', '3.1.0')
            ->json();

        $this->assertArrayHasKey('/resources/proc_suppliers_grid/records', $doc['paths']);
        $this->assertArrayNotHasKey('post', $doc['paths']['/resources/proc_suppliers_grid/records']);
        $this->assertArrayHasKey('post', $doc['paths']['/resources/proc_item_form/records']);
        $this->assertArrayNotHasKey('/resources/proc_items_grid/records', $doc['paths']);
        $this->assertArrayHasKey('ProcItemForm', $doc['components']['schemas']);
        $this->assertArrayHasKey('record.created', $doc['webhooks']);
    }

    public function test_admins_make_change_and_revoke_keys(): void
    {
        $this->actingAs($this->admin, 'sanctum');
        $grid = $this->metaId('proc_suppliers_grid');
        $form = $this->metaId('proc_item_form');

        $made = $this->postJson('/api/api-clients', ['name' => 'Warehouse app', 'scopes' => [['meta_id' => $grid, 'read' => true]]])
            ->assertCreated()
            ->assertJsonPath('name', 'Warehouse app')
            ->assertJsonPath('scopes.0', ['meta_id' => $grid, 'read' => true, 'write' => false])
            ->json();
        $this->assertNotEmpty($made['key']);

        $this->getJson('/api/api-clients')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonMissingPath('data.0.key');

        $this->putJson("/api/api-clients/{$made['id']}", ['scopes' => [['meta_id' => $form, 'write' => true]]])
            ->assertOk()
            ->assertJsonPath('scopes.0', ['meta_id' => $form, 'read' => true, 'write' => true]);

        $this->deleteJson("/api/api-clients/{$made['id']}")->assertNoContent();
        $this->assertNull(PersonalAccessToken::find($made['id']));
    }

    public function test_only_grids_and_forms_can_be_shared(): void
    {
        $this->actingAs($this->admin, 'sanctum');
        $app = Meta::whereHas('type', fn ($q) => $q->whereNotIn('code', ApiClients::RESOURCE_TYPES))->value('id');

        $this->postJson('/api/api-clients', ['name' => 'X', 'scopes' => [['meta_id' => $app, 'read' => true]]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['scopes']);
    }

    public function test_only_admins_manage_keys(): void
    {
        $member = User::factory()->create();
        $this->actingAs($member, 'sanctum');

        $this->getJson('/api/api-clients')->assertForbidden();
        $this->postJson('/api/api-clients', ['name' => 'X', 'scopes' => [['meta_id' => $this->metaId('proc_suppliers_grid'), 'read' => true]]])
            ->assertForbidden();
    }

    public function test_another_app_reads_assets_and_opens_a_work_order(): void
    {
        $this->seed(EamDemoSeeder::class);
        $key = $this->key([
            ['meta_id' => $this->metaId('eam_assets_grid'), 'read' => true],
            ['meta_id' => $this->metaId('eam_work_order_form'), 'write' => true],
        ]);

        $asset = $this->withToken($key)->getJson('/api/v1/resources/eam_assets_grid/records?per_page=1')
            ->assertOk()
            ->json('data.0.id');

        $made = $this->withToken($key)->postJson('/api/v1/resources/eam_work_order_form/records', [
            'asset_id' => $asset, 'title' => 'Vibration alarm from the monitoring app',
        ])->assertCreated()->json();

        // Numbered and defaulted the way the app's own form does it.
        $this->assertStringStartsWith('WO-', $made['wo_no']);
        $this->assertSame('open', $made['status']);
        $this->assertSame($asset, DB::table('eam_work_orders')->where('id', $made['id'])->value('asset_id'));
    }
}
