<?php

namespace Tests\Feature;

use App\Models\Meta;
use App\Models\User;
use Database\Seeders\ProcurementDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** POST /run: what form scripts' run(code, params, field) calls. */
class ScriptRunTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ProcurementDemoSeeder::class);
        Sanctum::actingAs(User::factory()->admin()->create());
    }

    public function test_meta_gives_the_meta_a_code_opens_and_hides_ones_that_cannot_be_opened(): void
    {
        $grid = Meta::where('code', 'proc_orders_grid')->firstOrFail();

        $this->getJson('/api/run/meta?code=proc_orders_grid')->assertOk()
            ->assertJson(['id' => $grid->id, 'type' => 'datagrid']);
        $this->getJson('/api/run/meta?code=no_such_meta')->assertNotFound();

        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/run/meta?code=proc_orders_grid')->assertNotFound();
    }

    public function test_a_get_gives_its_first_row_and_nothing_found_gives_an_empty_object(): void
    {
        $order = DB::table('proc_purchase_orders')->first();

        $this->postJson('/api/run', ['code' => 'proc_order_get', 'params' => ['id' => $order->id]])->assertOk()
            ->assertJsonPath('type', 'get')
            ->assertJsonPath('result.po_number', $order->po_number);
        $this->postJson('/api/run', ['code' => 'proc_order_get', 'params' => ['id' => 0]])->assertOk()
            ->assertExactJson(['type' => 'get', 'result' => []]);
    }

    public function test_a_form_saves_a_record_through_its_checks_and_gives_it_back(): void
    {
        $response = $this->postJson('/api/run', ['code' => 'proc_item_form', 'params' => ['code' => 'RUN-1', 'name' => 'Desk lamp', 'unit_price' => 12]])
            ->assertOk()->assertJsonPath('type', 'form')->assertJsonPath('result.name', 'Desk lamp');
        $this->assertSame('RUN-1', DB::table('proc_items')->where('id', $response->json('result.id'))->value('code'));

        $this->postJson('/api/run', ['code' => 'proc_item_form', 'params' => ['code' => 'RUN-1', 'name' => 'Again', 'unit_price' => 1]])
            ->assertUnprocessable();
    }

    public function test_a_stage_query_runs_and_gives_the_rows_changed(): void
    {
        $query = Meta::create([
            'code' => 'proc_rename_items', 'name' => 'Rename items', 'type_id' => DB::table('meta_types')->where('code', 'stage_query')->value('id'),
            'query_string' => "UPDATE proc_items SET name = name || '!' WHERE code = :code", 'is_active' => true,
        ]);
        DB::table('meta_params')->insert(['main_meta_id' => $query->id, 'order_number' => 1, 'field_path' => 'code', 'param_name' => 'code', 'label_name' => 'Code', 'data_type' => 'string', 'is_show' => true]);
        $code = DB::table('proc_items')->value('code');

        $this->postJson('/api/run', ['code' => 'proc_rename_items', 'params' => ['code' => $code]])->assertOk()
            ->assertJsonPath('type', 'stage_query')->assertJsonPath('result.affected', 1);
    }

    public function test_rows_gives_a_grids_rows_with_exactly_these_values_and_refuses_other_kinds(): void
    {
        $category = DB::table('proc_items')->value('category');
        $expected = DB::table('proc_items')->where('category', $category)->count();

        $rows = $this->postJson('/api/run/rows', ['code' => 'proc_items_grid', 'filter' => ['category' => $category]])->assertOk()->json('rows');
        $this->assertCount($expected, $rows);
        $this->assertSame([$category], array_values(array_unique(array_column($rows, 'category'))));

        $this->postJson('/api/run/rows', ['code' => 'proc_order_get'])->assertUnprocessable();
        $this->postJson('/api/run/rows', ['code' => 'no_such_meta'])->assertNotFound();
    }

    public function test_config_gives_everyones_values_with_the_persons_own_and_picks_in_their_place(): void
    {
        $user = User::factory()->admin()->create();
        Sanctum::actingAs($user);
        $now = now();
        $hours = DB::table('config')->insertGetId(['code' => 'demo.hours', 'value_type' => 'integer', 'created_at' => $now, 'updated_at' => $now]);
        $on = DB::table('config')->insertGetId(['code' => 'demo.on', 'value_type' => 'boolean', 'created_at' => $now, 'updated_at' => $now]);
        $yes = DB::table('config_value')->insertGetId(['config_id' => $on, 'value' => '1', 'description' => 'Yes', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('config_user_value')->insert([
            ['config_id' => $hours, 'user_id' => null, 'value' => '24', 'config_value_id' => null, 'created_at' => $now, 'updated_at' => $now],
            ['config_id' => $hours, 'user_id' => $user->id, 'value' => '6', 'config_value_id' => null, 'created_at' => $now, 'updated_at' => $now],
            ['config_id' => $hours, 'user_id' => $user->id + 1, 'value' => '99', 'config_value_id' => null, 'created_at' => $now, 'updated_at' => $now],
            ['config_id' => $on, 'user_id' => null, 'value' => null, 'config_value_id' => $yes, 'created_at' => $now, 'updated_at' => $now],
        ]);

        $this->getJson('/api/run/config')->assertOk()->assertExactJson(['demo.hours' => '6', 'demo.on' => '1']);
    }

    public function test_unknown_closed_and_unrunnable_metas_are_refused(): void
    {
        $this->postJson('/api/run', ['code' => 'no_such_meta'])->assertNotFound();
        $this->postJson('/api/run', ['code' => Meta::whereHas('type', fn ($q) => $q->where('code', 'datagrid'))->value('code')])
            ->assertUnprocessable()->assertJsonPath('message', fn (string $m) => str_contains($m, 'get, a form or a stage query'));

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/run', ['code' => 'proc_order_get', 'params' => ['id' => 1]])->assertNotFound();
    }
}
