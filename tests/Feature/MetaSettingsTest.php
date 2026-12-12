<?php

namespace Tests\Feature;

use App\Models\Meta;
use App\Models\MetaApp;
use App\Models\MetaDatagrid;
use App\Models\MetaForm;
use App\Models\MetaMetaMap;
use App\Models\MetaParam;
use App\Models\MetaStyle;
use App\Models\MetaType;
use App\Models\User;
use App\Support\MetaSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Settings kept in their own tables and columns, still shown and taken inside json_config (MetaSettings). */
class MetaSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Sanctum::actingAs(User::factory()->admin()->create());
    }

    private function meta(string $code, string $type, array $config = []): Meta
    {
        return Meta::create(['code' => $code, 'name' => ucfirst($code), 'type_id' => MetaType::where('code', $type)->value('id'), 'is_active' => true, 'json_config' => $config ?: null]);
    }

    private function column(Meta $meta, string $field, array $extra = []): MetaParam
    {
        return MetaParam::create(['main_meta_id' => $meta->id, 'order_number' => 1, 'field_path' => $field, 'param_name' => $field, 'data_type' => 'string', 'is_show' => true] + $extra);
    }

    private function stored(int $id): ?array
    {
        return json_decode((string) DB::table('metas')->where('id', $id)->value('json_config'), true);
    }

    public function test_a_grids_settings_and_style_rules_have_tables_and_read_back_in_json_config(): void
    {
        $grid = $this->meta('orders', 'datagrid');
        $this->column($grid, 'amount');
        $config = [
            'sort' => [['field' => 'amount', 'dir' => 'desc']], 'group_by' => ['status'], 'filter_layout' => 'sidebar', 'frozen_columns' => 2,
            'row_numbers' => true, 'row_height' => 'sm', 'pagination' => false, 'page_sizes' => [25, 50], 'height' => 400,
            'styles' => [['when' => 'amount > 100', 'field' => 'amount', 'bold' => true, 'italic' => true, 'color' => 'red'], ['background' => 'yellow']],
        ];

        // No card views any more: view and view_buttons are dropped.
        $sent = [...$config, 'view' => 'cards', 'view_buttons' => ['tiles']];
        $this->assertEquals($config, $this->putJson("/api/metas/{$grid->id}", ['json_config' => $sent])->assertOk()->json('json_config'));

        // Everything has a table: nothing stays in json_config.
        $this->assertNull($this->stored($grid->id));
        $row = MetaDatagrid::where('meta_id', $grid->id)->sole();
        $this->assertSame([2, true, false, [25, 50]], [$row->frozen_columns, $row->row_numbers, $row->pagination, $row->page_sizes]);
        $this->assertSame('sidebar', DB::table('metas')->where('id', $grid->id)->value('filter_layout'));
        $rules = MetaStyle::where('meta_id', $grid->id)->orderBy('order_number')->get();
        $this->assertSame(['amount > 100', 'bold,italic', 'red', null], [$rules[0]->criteria, $rules[0]->text_style, $rules[0]->text_color, $rules[0]->background_color]);
        $this->assertSame(MetaParam::where('main_meta_id', $grid->id)->value('id'), $rules[0]->param_id);
        $this->assertNull($rules[1]->param_id);

        // json_config is set whole: what it leaves out is cleared.
        $this->putJson("/api/metas/{$grid->id}", ['json_config' => ['row_numbers' => false]])->assertOk()->assertJsonPath('json_config', ['row_numbers' => false]);
        $this->assertSame(0, MetaStyle::where('meta_id', $grid->id)->count());
        $this->assertNull(MetaDatagrid::where('meta_id', $grid->id)->value('frozen_columns'));
        $this->assertNull(DB::table('metas')->where('id', $grid->id)->value('filter_layout'));
    }

    public function test_a_grid_version_from_when_filter_layout_was_in_meta_datagrids_restores_it(): void
    {
        $grid = $this->meta('orders', 'datagrid');
        $versionId = DB::table('meta_versions')->insertGetId([
            'meta_id' => $grid->id, 'version_no' => 99, 'code' => 'orders', 'name' => 'orders', 'hash' => str_repeat('0', 64), 'created_at' => now(),
            'snapshot' => json_encode([
                'meta' => [...Meta::find($grid->id)->getAttributes(), 'json_config' => null],
                'parts' => ['grid' => [['id' => 9, 'meta_id' => $grid->id, 'filter_layout' => 'panel', 'row_numbers' => 1]]],
            ]),
        ]);

        $this->postJson("/api/meta-versions/{$versionId}/restore")->assertSuccessful();
        $this->assertSame('panel', DB::table('metas')->where('id', $grid->id)->value('filter_layout'));
        $this->assertEquals(['filter_layout' => 'panel', 'row_numbers' => true], $grid->fresh()->json_config);
    }

    public function test_a_forms_settings_have_a_table(): void
    {
        $report = $this->meta('order_report', 'report');
        $form = $this->meta('order_form', 'form');
        $config = ['layout' => 'tabs', 'save_and_add' => true, 'process_main_at' => ['x' => 20, 'y' => 40], 'print_meta_id' => $report->id];

        $this->putJson("/api/metas/{$form->id}", ['json_config' => $config])->assertOk()->assertJsonPath('json_config', $config);
        $this->assertNull($this->stored($form->id));
        $this->assertSame(['tabs', true, $report->id], [MetaForm::where('meta_id', $form->id)->value('layout'), (bool) MetaForm::where('meta_id', $form->id)->value('save_and_add'), MetaForm::where('meta_id', $form->id)->value('print_meta_id')]);

        // The report gone, Save and print goes with it.
        $report->delete();
        $this->assertNull(MetaForm::where('meta_id', $form->id)->value('print_meta_id'));
    }

    public function test_an_apps_settings_screens_path_and_tab_style_have_columns(): void
    {
        $menu = $this->meta('glass_menu', 'menu_style');
        $app = $this->meta('sales_app', 'app');
        $config = ['menu_style' => 'floating', 'menu_style_meta_id' => $menu->id, 'path' => '/projects', 'menu_side' => 'right', 'show_cover' => true, 'mobile' => ['enabled' => true, 'package_id' => 'mn.wand.sales']];

        $this->assertEquals($config, $this->putJson("/api/metas/{$app->id}", ['json_config' => $config])->assertOk()->json('json_config'));
        $stored = DB::table('metas')->where('id', $app->id)->first(['path', 'style', 'ref_meta_id', 'json_config']);
        $this->assertSame(['/projects', 'floating', $menu->id, null], [$stored->path, $stored->style, (int) $stored->ref_meta_id, $stored->json_config]);
        $this->assertSame(['right', true], [MetaApp::where('meta_id', $app->id)->value('menu_side'), (bool) MetaApp::where('meta_id', $app->id)->value('show_cover')]);

        // A package id is still one app's only.
        $other = $this->meta('other_app', 'app');
        $this->putJson("/api/metas/{$other->id}", ['json_config' => ['mobile' => ['enabled' => true, 'package_id' => 'mn.wand.sales']]])->assertJsonValidationErrors('json_config.mobile.package_id');

        $screen = $this->meta('account', 'screen', ['path' => '/market/account']);
        $this->assertSame('/market/account', DB::table('metas')->where('id', $screen->id)->value('path'));
        $tabs = $this->meta('setup_tabs', 'tabs', ['tab_style' => 'pills']);
        $this->assertSame(['pills', null], [DB::table('metas')->where('id', $tabs->id)->value('style'), $this->stored($tabs->id)]);
        $this->assertSame(['tab_style' => 'pills'], $tabs->fresh()->json_config);
    }

    public function test_a_workspaces_header_fields_are_params_and_the_title_field_is_label(): void
    {
        $workspace = $this->meta('order_workspace', 'workspace', ['header' => ['code', 'status'], 'title_field' => 'title']);

        $header = MetaParam::withoutGlobalScope('fields')->where(['main_meta_id' => $workspace->id, 'data_type' => 'header'])->orderBy('order_number')->get();
        $this->assertSame([['code', true, false], ['status', true, false], ['title', false, true]], $header->map(fn ($p) => [$p->field_path, $p->is_show, $p->is_label])->all());
        // They're settings, not the workspace's sections.
        $this->getJson("/api/metas/{$workspace->id}/params")->assertOk()->assertExactJson([]);
        $this->assertSame(['header' => ['code', 'status'], 'title_field' => 'title'], $workspace->fresh()->json_config);
    }

    public function test_a_gantt_and_a_calendar_have_buttons_and_a_drilldown_as_a_grid_does(): void
    {
        $target = $this->meta('task_form', 'form');
        foreach (['gantt', 'calendar'] as $type) {
            $meta = $this->meta("tasks_{$type}", $type);
            $drill = ['meta_id' => $target->id, 'params' => ['id' => 'id'], 'open_in' => 'modal', 'label' => 'Open task'];
            $this->putJson("/api/metas/{$meta->id}", ['json_config_patch' => ['drilldown' => $drill]])->assertOk();
            $this->assertEquals($drill, $this->getJson("/api/metas/{$meta->id}")->json('json_config.drilldown'));

            $this->postJson("/api/metas/{$meta->id}/actions", ['action' => 'edit', 'label' => 'Edit', 'form_meta_id' => $target->id, 'needs_row' => true])->assertCreated();
            $this->assertSame(['Edit'], $this->getJson("/api/metas/{$meta->id}/actions")->assertOk()->json('*.label'));
        }
    }

    public function test_a_columns_drilldown_is_a_param_under_it(): void
    {
        $target = $this->meta('order_report', 'report');
        $grid = $this->meta('orders', 'datagrid');
        $column = $this->column($grid, 'order_no');

        $this->putJson("/api/params/{$column->id}", ['json_config' => ['drilldown' => ['meta_id' => $target->id, 'params' => ['id' => 'id'], 'open_in' => 'page']]])->assertOk()
            ->assertJsonPath('json_config.drilldown', ['meta_id' => $target->id, 'params' => ['id' => 'id'], 'open_in' => 'page']);

        $drill = MetaParam::withoutGlobalScope('fields')->where(['parent_id' => $column->id, 'data_type' => 'drilldown'])->sole();
        $this->assertSame([$target->id, 'page'], [$drill->ref_meta_id, $drill->render_type]);
        $this->assertSame($drill->id, MetaMetaMap::where(['type' => 'drilldown', 'trg_path' => 'id'])->value('src_param_id'));
        $this->assertSame(['order_no'], collect($this->getJson("/api/metas/{$grid->id}/params")->json())->pluck('field_path')->all());

        $this->putJson("/api/params/{$column->id}", ['json_config' => null])->assertOk();
        $this->assertFalse(MetaParam::withoutGlobalScope('fields')->where('parent_id', $column->id)->exists());
    }

    public function test_a_gantts_fields_are_params_with_a_position(): void
    {
        $gantt = $this->meta('timeline', 'gantt');
        $start = $this->column($gantt, 'start_date');
        $name = $this->column($gantt, 'name');
        $config = ['start_field' => 'start_date', 'end_field' => 'end_date', 'title_field' => 'name'];

        $this->assertEquals($config, $this->putJson("/api/metas/{$gantt->id}", ['json_config' => $config])->assertOk()->json('json_config'));
        $this->assertNull($this->stored($gantt->id));
        // No colour list: a bar's colour is its colour field's value.
        $this->putJson("/api/metas/{$gantt->id}", ['json_config_patch' => ['colors' => ['done' => 'green']]])->assertOk();
        $this->assertArrayNotHasKey('colors', $gantt->fresh()->json_config);
        $this->assertSame(['start', 'title'], [$start->fresh()->position, $name->fresh()->position]);
        // A field it didn't have is added, hidden.
        $end = MetaParam::where(['main_meta_id' => $gantt->id, 'field_path' => 'end_date'])->sole();
        $this->assertSame(['end', false, 'date'], [$end->position, $end->is_show, $end->data_type]);

        // Giving a position to another field takes it from the first.
        $this->putJson("/api/params/{$name->id}", ['position' => 'start'])->assertOk();
        $this->assertNull($start->fresh()->position);
        $this->assertSame('name', $gantt->fresh()->json_config['start_field']);
        $this->assertArrayNotHasKey('title_field', $gantt->fresh()->json_config);
        $this->putJson("/api/params/{$name->id}", ['position' => 'middle'])->assertJsonValidationErrors('position');
    }

    public function test_a_matrixs_settings_are_its_params(): void
    {
        $items = $this->meta('items_grid', 'datagrid');
        $bidders = $this->meta('bidders_grid', 'datagrid');
        $matrix = $this->meta('prices', 'matrix');
        $config = [
            'rows' => ['meta_id' => $items->id, 'label' => 'name'], 'columns' => ['meta_id' => $bidders->id, 'label' => 'name'],
            'cell' => ['row' => 'item_id', 'column' => 'bidder_id', 'value' => 'unit_price', 'type' => 'decimal'],
            'best' => 'min', 'weight' => 'quantity', 'total' => 'amount',
        ];

        $this->assertEquals($config, $this->putJson("/api/metas/{$matrix->id}", ['json_config' => $config])->assertOk()->json('json_config'));
        $this->assertNull($this->stored($matrix->id));
        $params = MetaParam::where('main_meta_id', $matrix->id)->orderBy('order_number')->get();
        $this->assertSame(
            [['row', 'item_id', $items->id, 'name', null], ['column', 'bidder_id', $bidders->id, 'name', null], ['value', 'unit_price', null, null, 'min'], ['weight', 'quantity', null, null, 'sum']],
            $params->map(fn (MetaParam $p) => [$p->position, $p->field_path, $p->ref_meta_id, $p->display_field, $p->group_type])->all(),
        );
        $this->assertFalse(MetaMetaMap::where('src_meta_id', $matrix->id)->exists());

        // A patch changes only what it holds: no weight, and a plain average per column.
        $this->putJson("/api/metas/{$matrix->id}", ['json_config_patch' => ['weight' => null, 'total' => 'avg', 'best' => null]])->assertOk();
        $this->assertEquals([...array_diff_key($config, ['weight' => 1, 'best' => 1]), 'total' => 'avg'], $matrix->fresh()->json_config);
        $this->assertSame('weighted', ($this->putJson("/api/metas/{$matrix->id}", ['json_config_patch' => ['total' => 'weighted']])->json('json_config.total')));
    }

    public function test_an_excel_imports_mode_is_its_sub_type_and_its_keys_are_label_params(): void
    {
        $import = $this->meta('items_import', 'excel_import');
        $code = $this->column($import, 'code');
        $name = $this->column($import, 'name');
        $config = ['mode' => 'upsert', 'key' => ['code', 'name']];

        $this->assertEquals($config, $this->putJson("/api/metas/{$import->id}", ['json_config' => $config])->assertOk()->json('json_config'));
        $this->assertNull($this->stored($import->id));
        $this->assertSame('excel_import_upsert', DB::table('meta_types')->where('id', $import->fresh()->sub_meta_type_id)->value('code'));
        $this->assertSame([true, true], [$code->fresh()->is_label, $name->fresh()->is_label]);

        // Adding every row: no keys, and no other setting touched.
        $this->putJson("/api/metas/{$import->id}", ['json_config_patch' => ['mode' => 'insert', 'key' => [], 'header_row' => 2]])->assertOk();
        $this->assertEquals(['mode' => 'insert', 'header_row' => 2], $import->fresh()->json_config);
        $this->assertFalse($code->fresh()->is_label);
    }

    public function test_settings_kept_the_old_way_move_into_their_tables(): void
    {
        // As a file or version from before: settings inside json_config, a drilldown and Save and print as map rows.
        $report = $this->meta('order_report', 'report');
        $typeId = fn (string $code) => MetaType::where('code', $code)->value('id');
        $grid = DB::table('metas')->insertGetId(['code' => 'old_grid', 'name' => 'Old grid', 'type_id' => $typeId('datagrid'), 'json_config' => json_encode(['row_numbers' => true, 'drilldown' => ['label' => 'Print']])]);
        DB::table('meta_meta_map')->insert(['src_meta_id' => $grid, 'trg_meta_id' => $report->id, 'src_path' => 'id', 'trg_path' => 'id', 'type' => 'drilldown']);
        $form = DB::table('metas')->insertGetId(['code' => 'old_form', 'name' => 'Old form', 'type_id' => $typeId('form'), 'json_config' => json_encode(['layout' => 'wizard'])]);
        DB::table('meta_meta_map')->insert(['src_meta_id' => $form, 'trg_meta_id' => $report->id, 'type' => 'print']);

        MetaSettings::store($grid, false);
        MetaSettings::store($form, false);

        $this->assertNull($this->stored($grid));
        $this->assertSame(['row_numbers' => true, 'drilldown' => ['meta_id' => $report->id, 'params' => ['id' => 'id'], 'label' => 'Print']], json_decode(json_encode(Meta::find($grid)->json_config), true));
        $this->assertSame(['layout' => 'wizard', 'print_meta_id' => $report->id], Meta::find($form)->json_config);
        $this->assertSame(0, MetaMetaMap::where('type', 'print')->count());
    }
}
