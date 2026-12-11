<?php

namespace Tests\Feature;

use App\Models\Meta;
use App\Models\MetaParam;
use App\Models\MetaType;
use App\Models\User;
use Database\Seeders\MetaTypeSeeder;
use Database\Seeders\ProcurementDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** The query builder: query metas designed from tables, kept as params, compiled and read by grids. */
class QueryDesignTest extends TestCase
{
    use RefreshDatabase;

    private Meta $query;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([MetaTypeSeeder::class, ProcurementDemoSeeder::class]);
        Sanctum::actingAs(User::factory()->admin()->create());
        $this->query = $this->queryMeta('supplier_totals_query', 'Supplier totals');
    }

    private function queryMeta(string $code, string $name): Meta
    {
        return Meta::create(['code' => $code, 'name' => $name, 'type_id' => MetaType::where('code', 'query')->value('id'), 'is_active' => true]);
    }

    /** Orders per supplier: joined, grouped, counted, summed, filtered and sorted. */
    private function design(array $extra = []): array
    {
        return $extra + [
            'tables' => [
                ['key' => 'o', 'name' => 'proc_purchase_orders', 'x' => 20, 'y' => 20],
                ['key' => 's', 'name' => 'proc_suppliers', 'x' => 320, 'y' => 20, 'join' => ['type' => 'inner', 'on' => [
                    ['left' => ['table' => 'o', 'column' => 'supplier_id'], 'op' => '=', 'right' => ['table' => 's', 'column' => 'id']],
                ]]],
            ],
            'columns' => [
                ['expr' => ['table' => 's', 'column' => 'name'], 'alias' => 'supplier', 'label' => 'Supplier', 'show' => true],
                ['expr' => ['table' => 'o', 'column' => 'id'], 'alias' => 'orders', 'aggregate' => 'count', 'data_type' => 'integer', 'show' => true],
                ['expr' => ['table' => 'o', 'column' => 'total_amount'], 'alias' => 'total', 'aggregate' => 'sum', 'data_type' => 'decimal', 'show' => true, 'sort' => 'desc', 'sort_order' => 1],
            ],
            'where' => ['logic' => 'and', 'items' => [
                ['type' => 'condition', 'left' => ['table' => 'o', 'column' => 'total_amount'], 'op' => '>', 'value_type' => 'value', 'value' => '1000'],
                ['type' => 'condition', 'left' => ['table' => 'o', 'column' => 'order_date'], 'op' => '>=', 'value_type' => 'param', 'value' => 'from_date'],
            ]],
            'having' => ['logic' => 'and', 'items' => [
                ['type' => 'condition', 'left' => ['table' => 'o', 'column' => 'id'], 'aggregate' => 'count', 'op' => '>=', 'value_type' => 'value', 'value' => '1'],
            ]],
        ];
    }

    /** What the design should give, worked out with Laravel's query builder. */
    private function expected(?string $fromDate = null): array
    {
        return DB::table('proc_purchase_orders as o')->join('proc_suppliers as s', 'o.supplier_id', '=', 's.id')
            ->where('o.total_amount', '>', 1000)->when($fromDate, fn ($q) => $q->where('o.order_date', '>=', $fromDate))
            ->groupBy('s.name')->selectRaw('s.name AS supplier, COUNT(o.id) AS orders, SUM(o.total_amount) AS total')
            ->orderByDesc('total')->get()->map(fn ($r) => [$r->supplier, (int) $r->orders, round((float) $r->total, 2)])->all();
    }

    private function rows(array $rows): array
    {
        return array_map(fn ($r) => [$r['supplier'], (int) $r['orders'], round((float) $r['total'], 2)], $rows);
    }

    public function test_it_lists_tables_and_views_with_their_columns_and_foreign_keys_but_not_system_tables(): void
    {
        $names = collect($this->getJson('/api/query-builder/tables')->assertOk()->json())->pluck('name');
        $this->assertContains('proc_purchase_orders', $names);
        $this->assertNotContains('users', $names);
        $this->assertNotContains('meta_params', $names);
        $this->assertNotContains('meta_tag_map', $names);
        $this->assertSame($names->count(), $names->unique()->count());

        $table = $this->getJson('/api/query-builder/tables/proc_purchase_orders')->assertOk()->json();
        $this->assertSame('decimal', collect($table['columns'])->firstWhere('name', 'total_amount')['data_type']);
        $this->assertContains('proc_suppliers', array_column($table['foreign_keys'], 'foreign_table'));

        $this->getJson('/api/query-builder/tables/users')->assertUnprocessable();
    }

    public function test_a_design_is_kept_as_params_and_compiled_to_sql_that_runs(): void
    {
        $saved = $this->putJson("/api/metas/{$this->query->id}/query-design", ['design' => $this->design()])->assertOk()->json();

        $this->assertSame(['from_date'], $saved['params']);
        $this->assertStringContainsString('GROUP BY', $saved['sql']);
        $this->assertStringContainsString('HAVING COUNT(', $saved['sql']);
        $this->assertSame($saved['sql'], $this->query->fresh()->query_string);
        $this->assertSame(2, MetaParam::where('main_meta_id', $this->query->id)->where('data_type', 'table')->count());
        $this->assertSame(3, MetaParam::where('main_meta_id', $this->query->id)->whereNull('parent_id')->whereNotIn('data_type', ['table', 'where', 'having'])->count());

        // Read back as it was drawn.
        $design = $this->getJson("/api/metas/{$this->query->id}/query-design")->assertOk()->json('design');
        $this->assertSame('s', $design['tables'][1]['key']);
        $this->assertSame('inner', $design['tables'][1]['join']['type']);
        $this->assertSame(320, $design['tables'][1]['x']);
        $this->assertSame(['supplier', 'orders', 'total'], array_column($design['columns'], 'alias'));
        $this->assertSame('from_date', $design['where']['items'][1]['value']);
        $this->assertSame('count', $design['having']['items'][0]['aggregate']);

        // An empty parameter leaves its condition out; a filled one applies.
        $all = $this->getJson("/api/metas/{$this->query->id}/query-design/rows")->assertOk()->json('rows');
        $this->assertSame($this->expected(), $this->rows($all));
        $from = DB::table('proc_purchase_orders')->orderBy('order_date')->skip(2)->value('order_date');
        $some = $this->getJson("/api/metas/{$this->query->id}/query-design/rows?params[from_date]={$from}")->assertOk()->json('rows');
        $this->assertSame($this->expected($from), $this->rows($some));
    }

    public function test_preview_runs_an_unsaved_design_and_changes_nothing(): void
    {
        $design = $this->design(['distinct' => true, 'limit' => 2]);
        $preview = $this->postJson("/api/metas/{$this->query->id}/query-design/preview", ['design' => $design])->assertOk()->json();

        $this->assertSame(['supplier', 'orders', 'total'], $preview['columns']);
        $this->assertSame(array_slice($this->expected(), 0, 2), $this->rows($preview['rows']));
        $this->assertNull($this->query->fresh()->query_string);
        $this->assertSame(0, MetaParam::where('main_meta_id', $this->query->id)->count());
    }

    public function test_it_refuses_unknown_columns_system_tables_and_unjoined_tables(): void
    {
        $bad = $this->design();
        $bad['columns'][0]['expr']['column'] = 'nope';
        $this->putJson("/api/metas/{$this->query->id}/query-design", ['design' => $bad])->assertUnprocessable()->assertJsonPath('message', '"s" has no column "nope".');

        $bad = $this->design();
        $bad['tables'][0]['name'] = 'users';
        $this->putJson("/api/metas/{$this->query->id}/query-design", ['design' => $bad])->assertUnprocessable();

        $bad = $this->design();
        $bad['tables'][1]['join']['on'] = [];
        $this->putJson("/api/metas/{$this->query->id}/query-design", ['design' => $bad])->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'Connect "s"'));

        $this->assertNull($this->query->fresh()->query_string);
    }

    public function test_a_query_can_read_another_as_a_sub_query_and_add_its_rows_but_not_read_itself(): void
    {
        $this->putJson("/api/metas/{$this->query->id}/query-design", ['design' => $this->design()])->assertOk();

        $big = $this->queryMeta('big_suppliers_query', 'Big suppliers');
        $design = [
            'tables' => [['key' => 't', 'source' => 'query', 'meta_id' => $this->query->id]],
            'columns' => [
                ['expr' => ['table' => 't', 'column' => 'supplier'], 'alias' => 'supplier', 'show' => true],
                ['expr' => ['table' => 't', 'column' => 'orders'], 'alias' => 'orders', 'show' => true],
                ['expr' => ['table' => 't', 'column' => 'total'], 'alias' => 'total', 'show' => true],
            ],
            'unions' => [['meta_id' => $this->query->id, 'all' => true]],
        ];
        $rows = $this->putJson("/api/metas/{$big->id}/query-design", ['design' => $design])->assertOk();
        $rows = $this->getJson("/api/metas/{$big->id}/query-design/rows")->assertOk()->json('rows');
        $this->assertCount(2 * count($this->expected()), $rows);

        // The first query reading the second, which reads it, would go round for ever.
        $loop = $this->design();
        $loop['tables'][] = ['key' => 'b', 'source' => 'query', 'meta_id' => $big->id, 'join' => ['type' => 'cross']];
        $this->putJson("/api/metas/{$this->query->id}/query-design", ['design' => $loop])->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'reads this query'));
    }

    public function test_any_meta_with_a_stored_select_is_a_source_with_its_columns_and_parameters(): void
    {
        $this->putJson("/api/metas/{$this->query->id}/query-design", ['design' => $this->design()])->assertOk();
        $sources = collect($this->getJson('/api/query-builder/sources')->assertOk()->json())->keyBy('code');

        $this->assertSame('datagrid', $sources['proc_supplier_orders_grid']['type']);
        $this->assertSame(['supplier_id'], $sources['proc_supplier_orders_grid']['params']);
        $this->assertSame('query', $sources['supplier_totals_query']['type']);
        $this->assertFalse($sources->has('proc_close_overdue_drafts'));

        $grid = $sources['proc_supplier_orders_grid']['id'];
        $columns = collect($this->getJson("/api/query-builder/sources/{$grid}")->assertOk()->json('columns'))->keyBy('name');
        $this->assertSame(['id', 'po_number', 'order_date', 'expected_date', 'total_amount', 'status_id'], $columns->keys()->all());
        $this->assertSame('decimal', $columns['total_amount']['data_type']);
    }

    public function test_a_stored_query_in_from_takes_values_and_parameters_but_not_columns(): void
    {
        $grid = Meta::where('code', 'proc_supplier_orders_grid')->value('id');
        $supplier = DB::table('proc_purchase_orders')->value('supplier_id');
        $design = fn (array $bind) => [
            'tables' => [['key' => 'so', 'source' => 'query', 'meta_id' => $grid, 'bind' => $bind]],
            'columns' => [['expr' => ['table' => 'so', 'column' => 'po_number'], 'alias' => 'po_number', 'show' => true, 'sort' => 'asc']],
        ];

        $rows = $this->postJson("/api/metas/{$this->query->id}/query-design/preview", ['design' => $design(['supplier_id' => ['value' => (string) $supplier]])])->assertOk()->json('rows');
        $this->assertSame(DB::table('proc_purchase_orders')->where('supplier_id', $supplier)->orderBy('po_number')->pluck('po_number')->all(), array_column($rows, 'po_number'));

        // Passed on as this query's own parameter, which a grid's filter fills.
        $saved = $this->putJson("/api/metas/{$this->query->id}/query-design", ['design' => $design(['supplier_id' => ['param' => 'vendor']])])->assertOk()->json();
        $this->assertSame(['vendor'], $saved['params']);
        $this->assertSame(['param' => 'vendor'], (array) $saved['design']['tables'][0]['bind']['supplier_id']);

        $this->putJson("/api/metas/{$this->query->id}/query-design", ['design' => $design(['supplier_id' => ['table' => 'so', 'column' => 'id']])])
            ->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'takes a value or a parameter'));
    }

    public function test_a_grid_made_from_a_query_reads_it_and_filters_by_its_parameters(): void
    {
        $this->putJson("/api/metas/{$this->query->id}/query-design", ['design' => $this->design()])->assertOk();

        $grid = $this->postJson("/api/metas/{$this->query->id}/query-design/grid")->assertCreated()->json();
        $this->assertSame($this->query->id, $grid['ref_meta_id']);
        $params = MetaParam::where('main_meta_id', $grid['id'])->get()->keyBy('field_path');
        $this->assertSame(['supplier', 'orders', 'total', 'from_date'], $params->keys()->all());
        $this->assertFalse($params['from_date']->is_show);
        $this->assertTrue($params['from_date']->is_criteria);

        $data = $this->getJson("/api/metas/{$grid['id']}/data?per_page=100")->assertOk()->json('data');
        $this->assertSame($this->expected(), $this->rows($data));

        $from = DB::table('proc_purchase_orders')->orderBy('order_date')->skip(2)->value('order_date');
        $data = $this->getJson("/api/metas/{$grid['id']}/data?per_page=100&filter[from_date]={$from}")->assertOk()->json('data');
        $this->assertSame($this->expected($from), $this->rows($data));
    }
}
