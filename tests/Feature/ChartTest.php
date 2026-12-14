<?php

namespace Tests\Feature;

use App\Models\Meta;
use App\Models\MetaParam;
use App\Models\MetaType;
use App\Models\User;
use Database\Seeders\ProcurementDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ChartTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ProcurementDemoSeeder::class);
        Sanctum::actingAs(User::factory()->admin()->create());
    }

    private function metaId(string $code): int
    {
        return Meta::where('code', $code)->value('id');
    }

    private function preview(string $code, array $config, array $range = [])
    {
        return $this->postJson("/api/metas/{$this->metaId($code)}/chart/preview", ['config' => $config] + $range);
    }

    public function test_kpi_sums_a_column_and_compares_with_the_period_before(): void
    {
        $this->getJson("/api/metas/{$this->metaId('proc_chart_spend')}/chart")
            ->assertOk()
            ->assertJsonPath('type', 'kpi')
            ->assertJsonPath('format', 'money')
            ->assertJsonPath('kpi.value', 16225000)
            ->assertJsonPath('kpi.previous', null);

        // Oct 9-16 holds two orders; the 8 days before hold the Oct 2 one.
        $this->getJson("/api/metas/{$this->metaId('proc_chart_spend')}/chart?from=2026-10-09&to=2026-10-16")
            ->assertOk()
            ->assertJsonPath('kpi.value', 11420000)
            ->assertJsonPath('kpi.previous', 605000);
    }

    public function test_groups_by_a_column_with_labels_from_a_lookup(): void
    {
        $this->getJson("/api/metas/{$this->metaId('proc_chart_spend_by_supplier')}/chart")
            ->assertOk()
            ->assertJsonCount(4, 'rows')
            ->assertJsonPath('series.0.label', 'Spend')
            ->assertJsonPath('rows.0.label', 'Northwind Electronics')
            ->assertJsonPath('rows.0.values.m0', 10180000);
    }

    public function test_buckets_dates_and_applies_filters(): void
    {
        $this->preview('proc_chart_spend_by_week', ['type' => 'line', 'x' => 'order_date', 'bucket' => 'month', 'measures' => [['agg' => 'count']]])
            ->assertOk()
            ->assertJsonCount(1, 'rows')
            ->assertJsonPath('rows.0.x', '2026-10')
            ->assertJsonPath('rows.0.values.m0', 4);

        $this->preview('proc_chart_spend_by_week', [
            'type' => 'column', 'x' => 'status', 'measures' => [['agg' => 'count']],
            'filters' => [['column' => 'total_amount', 'op' => '>', 'value' => 1000000]],
        ])->assertOk()->assertJsonCount(3, 'rows');
    }

    public function test_split_makes_a_series_per_value_and_pies_fold_the_rest(): void
    {
        $this->preview('proc_chart_requests_by_department', ['type' => 'column', 'x' => 'department', 'split' => 'status', 'measures' => [['agg' => 'count']]])
            ->assertOk()
            ->assertJsonCount(5, 'series')
            ->assertJsonCount(5, 'rows');

        $this->preview('proc_chart_requests_by_status', ['type' => 'pie', 'x' => 'status', 'limit' => 2, 'measures' => [['agg' => 'count']]])
            ->assertOk()
            ->assertJsonCount(2, 'rows')
            ->assertJsonPath('rows.1.label', 'Other')
            ->assertJsonPath('rows.1.values.m0', 4);
    }

    public function test_columns_list_the_table_with_kinds(): void
    {
        $columns = collect($this->getJson("/api/metas/{$this->metaId('proc_chart_spend')}/columns")->assertOk()->json())->pluck('kind', 'name');

        $this->assertSame('number', $columns['total_amount']);
        $this->assertSame('date', $columns['order_date']);
        $this->assertSame('text', $columns['po_number']);
    }

    public function test_unknown_columns_and_system_tables_are_refused(): void
    {
        $this->preview('proc_chart_spend', ['type' => 'column', 'x' => 'password', 'measures' => [['agg' => 'count']]])
            ->assertStatus(422);
        $this->preview('proc_chart_spend', ['type' => 'kpi', 'measures' => [['agg' => 'sum', 'column' => 'total_amount; DROP TABLE users']]])
            ->assertStatus(422);

        $chart = Meta::create(['code' => 'users_chart', 'name' => 'Users', 'type_id' => MetaType::where('code', 'chart')->value('id'), 'table_name' => 'users', 'json_config' => ['type' => 'kpi']]);
        $this->getJson("/api/metas/{$chart->id}/chart")->assertStatus(422);
    }

    public function test_values_group_by_split_and_filters_are_the_charts_params(): void
    {
        $id = $this->metaId('proc_chart_spend_by_week');
        $config = [
            'type' => 'column', 'x' => 'supplier_id', 'x_lookup' => ['meta_id' => $this->metaId('proc_suppliers_grid'), 'label_field' => 'name'], 'split' => 'status',
            'format' => 'money', 'bucket' => 'month', 'sort' => 'label', 'limit' => 5, 'date_field' => 'order_date',
            'measures' => [['agg' => 'sum', 'column' => 'total_amount', 'label' => 'Spend'], ['agg' => 'count']],
            'filters' => [['column' => 'total_amount', 'op' => '>', 'value' => 1000000, 'label' => 'Over']],
        ];
        $this->putJson("/api/metas/{$id}", ['json_config' => $config])->assertOk();

        $params = MetaParam::where('main_meta_id', $id)->orderBy('order_number')->get();
        $this->assertSame(
            [
                ['total_amount', 'sum', false, false, false, 'money'], ['', 'count', false, false, false, 'money'], ['supplier_id', null, true, false, false, 'month'],
                ['status', null, false, true, false, 'string'], ['total_amount', null, false, false, true, 'string'], ['order_date', null, false, false, true, 'date'],
            ],
            $params->map(fn ($p) => [$p->field_path, $p->group_type, $p->is_label, $p->is_parent, $p->is_criteria, $p->data_type])->all(),
        );
        $this->assertSame(['1000000', 'Over', 'name', 'label', '5'], [$params[4]->default_value, $params[4]->label_name, $params[2]->display_field, $params[2]->default_value, $params[2]->max_value]);
        // Nothing is left in json_config; the kind is a sub type of chart.
        $this->assertNull(DB::table('metas')->where('id', $id)->value('json_config'));
        $this->assertSame('chart_column', MetaType::whereKey(Meta::whereKey($id)->value('sub_meta_type_id'))->value('code'));
        $this->assertNotContains('chart_column', collect($this->getJson('/api/meta-types')->json())->pluck('code')->all());
        $this->assertEquals($config, $this->getJson("/api/metas/{$id}")->json('json_config'));
    }

    public function test_viewers_change_a_filters_value_and_an_empty_one_drops_it(): void
    {
        $id = $this->metaId('proc_chart_spend_by_week');
        $this->putJson("/api/metas/{$id}", ['json_config' => ['type' => 'column', 'x' => 'status', 'measures' => [['agg' => 'count']], 'filters' => [['column' => 'total_amount', 'op' => '>', 'value' => 1000000]]]])->assertOk();

        $this->getJson("/api/metas/{$id}/chart")->assertOk()->assertJsonCount(3, 'rows')
            ->assertJsonPath('filters.0.column', 'total_amount')->assertJsonPath('filters.0.label', 'Total amount')
            ->assertJsonPath('filters.0.value', 1000000)->assertJsonPath('filters.0.kind', 'number');
        $all = array_sum(array_column(array_column($this->getJson("/api/metas/{$id}/chart?filter[total_amount]=")->assertOk()->assertJsonPath('filters.0.current', null)->json('rows'), 'values'), 'm0'));
        $this->assertSame(4, $all);
        $this->getJson("/api/metas/{$id}/chart?filter[total_amount]=99999999999&filter[password]=x")->assertOk()->assertJsonCount(0, 'rows');
    }

    public function test_a_dashboards_filter_narrows_every_chart_that_has_its_column(): void
    {
        $id = $this->metaId('proc_chart_spend_by_week');
        $this->putJson("/api/metas/{$id}", ['json_config' => ['type' => 'column', 'x' => 'status', 'measures' => [['agg' => 'count']]]])->assertOk();
        $rows = $this->getJson("/api/metas/{$id}/chart")->assertOk()->json('rows');
        $status = $rows[0]['x'];
        $this->assertGreaterThan(1, count($rows));

        $dashboard = Meta::create(['code' => 'test_dash', 'name' => 'Test dashboard', 'type_id' => MetaType::where('code', 'dashboard')->value('id')]);
        MetaParam::create(['main_meta_id' => $dashboard->id, 'param_name' => 'status', 'field_path' => 'status', 'data_type' => 'string', 'is_criteria' => true, 'order_number' => 1, 'json_config' => ['options' => [['value' => $status, 'label' => $status]]]]);
        MetaParam::create(['main_meta_id' => $dashboard->id, 'param_name' => 'region', 'field_path' => 'region', 'data_type' => 'string', 'is_criteria' => true, 'order_number' => 2]);

        // Only rows with that status; the chart has no region column, so that filter is skipped; neither shows as the chart's own.
        $this->getJson("/api/metas/{$id}/chart?dashboard={$dashboard->id}&dash[status]={$status}&dash[region]=North")->assertOk()
            ->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.x', $status)->assertJsonCount(0, 'filters');
        // A column the dashboard has no filter on, or no dashboard, changes nothing.
        $this->getJson("/api/metas/{$id}/chart?dashboard={$dashboard->id}&dash[total_amount]=1")->assertOk()->assertJsonCount(count($rows), 'rows');
        $this->getJson("/api/metas/{$id}/chart?dash[status]={$status}")->assertOk()->assertJsonCount(count($rows), 'rows');
    }

    public function test_a_chart_without_table_or_sql_reads_its_query_meta(): void
    {
        $query = Meta::create(['code' => 'orders_query', 'name' => 'Orders query', 'type_id' => MetaType::where('code', 'query')->value('id'), 'query_string' => 'SELECT status, total_amount FROM proc_purchase_orders']);
        $chart = Meta::create(['code' => 'orders_by_status', 'name' => 'Orders by status', 'type_id' => MetaType::where('code', 'chart')->value('id'), 'ref_meta_id' => $query->id,
            'json_config' => ['type' => 'kpi', 'measures' => [['agg' => 'sum', 'column' => 'total_amount']]]]);

        $this->getJson("/api/metas/{$chart->id}/columns")->assertOk()->assertJsonPath('0.name', 'status');
        $this->getJson("/api/metas/{$chart->id}/chart")->assertOk()->assertJsonPath('kpi.value', 16225000);
    }

    public function test_only_admins_preview_or_list_columns(): void
    {
        $chart = $this->metaId('proc_chart_spend');
        Sanctum::actingAs($this->allow(User::factory()->create(), [$chart]));

        $this->getJson("/api/metas/{$chart}/chart")->assertOk();
        $this->postJson("/api/metas/{$chart}/chart/preview", ['config' => []])->assertForbidden();
        $this->getJson("/api/metas/{$chart}/columns")->assertForbidden();
    }
}
