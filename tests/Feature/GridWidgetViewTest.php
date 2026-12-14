<?php

namespace Tests\Feature;

use App\Models\Meta;
use App\Models\MetaMetaMap;
use App\Models\MetaParam;
use App\Models\MetaParamMap;
use App\Models\User;
use App\Models\Widget;
use Database\Seeders\ProcurementDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class GridWidgetViewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ProcurementDemoSeeder::class);
        Sanctum::actingAs(User::factory()->admin()->create());
    }

    private function grid(): Meta
    {
        return Meta::where('code', 'proc_suppliers_grid')->firstOrFail();
    }

    public function test_widget_settings_are_params_of_its_settings_meta(): void
    {
        $stat = Widget::where('code', 'stat')->firstOrFail();
        $meta = $stat->settingsMeta()->firstOrFail();
        $this->assertSame('widget_def', $meta->type->code);

        // The API still reads them as props, in order, with typed defaults.
        $props = collect($this->getJson('/api/widgets')->assertOk()->json())->firstWhere('code', 'stat')['props'];
        $this->assertSame(MetaParam::where('main_meta_id', $meta->id)->whereNull('parent_id')->orderBy('order_number')->pluck('field_path')->all(), array_column($props, 'key'));

        // Saving props keeps a setting's param (matched by key) and its id.
        $first = MetaParam::where('main_meta_id', $meta->id)->orderBy('order_number')->first();
        $widget = $this->postJson('/api/widgets', [
            'code' => 'person', 'name' => 'Person', 'renderer' => 'drawing',
            'props' => [
                ['key' => 'name', 'label' => 'Name', 'type' => 'text', 'default' => 'Someone'],
                ['key' => 'size', 'label' => 'Size', 'type' => 'number', 'default' => 3],
                ['key' => 'rows', 'label' => 'Rows', 'type' => 'list', 'fields' => [['key' => 'line', 'label' => 'Line', 'type' => 'text']]],
            ],
        ])->assertCreated()->json();
        $this->assertSame(3, $widget['props'][1]['default']);
        $this->assertSame('line', $widget['props'][2]['fields'][0]['key']);

        $settings = Widget::find($widget['id'])->settingsMeta()->firstOrFail();
        $nameId = MetaParam::where('main_meta_id', $settings->id)->where('field_path', 'name')->value('id');
        $this->putJson("/api/widgets/{$widget['id']}", ['props' => [
            ['key' => 'name', 'label' => 'Full name', 'type' => 'text'],
        ]])->assertOk()->assertJsonPath('props.0.label', 'Full name');
        $this->assertSame($nameId, MetaParam::where('main_meta_id', $settings->id)->where('field_path', 'name')->value('id'));
        $this->assertSame(1, MetaParam::where('main_meta_id', $settings->id)->count());
        $this->assertNotNull($first);
    }

    public function test_a_grid_shows_its_rows_as_widgets_with_columns_mapped_to_settings(): void
    {
        $grid = $this->grid();
        $column = MetaParam::where('main_meta_id', $grid->id)->where('is_show', true)->orderBy('order_number')->value('field_path');
        $stat = Widget::where('code', 'stat')->firstOrFail();
        $heading = Widget::where('code', 'heading')->firstOrFail();
        $statKey = $stat->props[0]['key'];

        $views = $this->putJson("/api/metas/{$grid->id}/widget-views", ['views' => [
            ['widget_id' => $stat->id, 'map' => [$statKey => $column]],
            ['widget_id' => $heading->id, 'map' => []],
        ]])->assertOk()->json();

        $this->assertCount(2, $views);
        $this->assertSame('stat', $views[0]['widget']['code']);
        $this->assertSame($column, $views[0]['map'][$statKey]);
        $link = MetaMetaMap::find($views[0]['id']);
        $this->assertSame('widget_view', $link->type);
        $this->assertSame($stat->settingsMeta()->value('id'), $link->trg_meta_id);
        $this->assertSame(1, MetaParamMap::where('meta_map_id', $link->id)->count());

        // Read back as saved; dropping a view removes its link and mappings.
        $this->getJson("/api/metas/{$grid->id}/widget-views")->assertOk()->assertJsonPath('1.widget.code', 'heading');
        $this->putJson("/api/metas/{$grid->id}/widget-views", ['views' => [['id' => $views[1]['id'], 'widget_id' => $heading->id, 'map' => []]]])
            ->assertOk()->assertJsonCount(1);
        $this->assertDatabaseMissing('meta_meta_map', ['id' => $link->id]);
        $this->assertDatabaseMissing('meta_param_map', ['meta_map_id' => $link->id]);

        // Unknown settings and columns are refused.
        $this->putJson("/api/metas/{$grid->id}/widget-views", ['views' => [['widget_id' => $stat->id, 'map' => ['nope' => $column]]]])->assertUnprocessable();
        $this->putJson("/api/metas/{$grid->id}/widget-views", ['views' => [['widget_id' => $stat->id, 'map' => [$statKey => 'nope']]]])->assertUnprocessable();
    }

    public function test_a_line_form_shows_its_lines_as_widgets(): void
    {
        $lineForm = Meta::where('code', 'proc_order_line_form')->firstOrFail();
        $column = MetaParam::where('main_meta_id', $lineForm->id)->where('field_path', 'quantity')->value('field_path');
        $stat = Widget::where('code', 'stat')->firstOrFail();

        $this->putJson("/api/metas/{$lineForm->id}/widget-views", ['views' => [['widget_id' => $stat->id, 'map' => [$stat->props[0]['key'] => $column]]]])
            ->assertOk()->assertJsonPath('0.widget.code', 'stat');

        // Its lines show as one widget, with no switch: a second view is refused.
        $this->putJson("/api/metas/{$lineForm->id}/widget-views", ['views' => [['widget_id' => $stat->id, 'map' => []], ['widget_id' => $stat->id, 'map' => []]]])
            ->assertUnprocessable()->assertJsonValidationErrors('views');
    }

    public function test_removing_a_widget_takes_its_settings_and_grid_views_with_it(): void
    {
        $grid = $this->grid();
        $widget = $this->postJson('/api/widgets', ['code' => 'tmp_card', 'name' => 'Tmp', 'renderer' => 'text', 'props' => [['key' => 'text', 'label' => 'Text', 'type' => 'text']]])->assertCreated()->json();
        $column = MetaParam::where('main_meta_id', $grid->id)->value('field_path');
        $views = $this->putJson("/api/metas/{$grid->id}/widget-views", ['views' => [['widget_id' => $widget['id'], 'map' => ['text' => $column]]]])->assertOk()->json();
        $settingsId = Widget::find($widget['id'])->settingsMeta()->value('id');

        $this->deleteJson("/api/widgets/{$widget['id']}")->assertNoContent();
        $this->assertDatabaseMissing('metas', ['id' => $settingsId]);
        $this->assertDatabaseMissing('meta_meta_map', ['id' => $views[0]['id']]);
        $this->getJson("/api/metas/{$grid->id}/widget-views")->assertOk()->assertJsonCount(0);
    }
}
