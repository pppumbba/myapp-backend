<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Meta;
use App\Models\MetaMetaMap;
use App\Models\MetaParam;
use App\Models\MetaParamMap;
use App\Models\Widget;
use App\Support\Access;
use App\Support\WidgetSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A datagrid's widget views: each shows the grid's rows as one library widget, a view button
 * beside the table's. A view is a meta_meta_map row (type widget_view, grid → the widget's
 * settings meta); its meta_param_map rows say which column fills which setting.
 */
class GridWidgetViewController extends Controller
{
    public const TYPE = 'widget_view';

    /** The types that list rows: grids, and forms (a detail's line form shows its lines). */
    private const GRID_TYPES = ['datagrid', 'statement', 'form'];

    /**
     * GET /metas/{meta}/widget-views
     * [{id, widget (with props), map: {setting key: column field_path}}], in the order they were added.
     */
    public function index(Request $request, Meta $meta): JsonResponse
    {
        Access::require($request->user(), $meta, 'view');

        return response()->json($this->views($meta));
    }

    /**
     * PUT /metas/{meta}/widget-views
     * views: [{id?, widget_id, map: {setting key: column field_path}}] — the whole list: views
     * left out are removed, with their mappings.
     */
    public function save(Request $request, Meta $meta): JsonResponse
    {
        Access::requireDesign($request->user(), $meta);
        $meta->loadMissing('type');
        abort_unless(in_array($meta->type?->code, self::GRID_TYPES, true), 422, __('Only a datagrid or a line form shows its rows as widgets.'));
        $data = $request->validate([
            // A line form's lines show as one widget (no switch), so it has at most one.
            'views' => ['present', 'array', $meta->type?->code === 'form' ? 'max:1' : 'max:20'],
            'views.*.id' => ['nullable', 'integer'],
            'views.*.widget_id' => ['required', 'integer', 'exists:widgets,id'],
            'views.*.map' => ['present', 'array'],
            'views.*.map.*' => ['nullable', 'string', 'max:255'],
        ]);

        $columns = MetaParam::where('main_meta_id', $meta->id)->get()->keyBy('field_path');
        $existing = $this->links($meta)->keyBy('id');

        DB::transaction(function () use ($data, $meta, $columns, $existing) {
            $kept = [];
            foreach ($data['views'] as $view) {
                $widget = Widget::findOrFail($view['widget_id']);
                $settingsMeta = WidgetSettings::meta($widget);
                $link = isset($view['id']) ? $existing->get((int) $view['id']) : null;
                if ($link) {
                    $link->update(['trg_meta_id' => $settingsMeta->id]);
                } else {
                    $link = MetaMetaMap::create(['src_meta_id' => $meta->id, 'trg_meta_id' => $settingsMeta->id, 'type' => self::TYPE]);
                }
                $kept[] = $link->id;

                // Top-level settings only: a list setting's rows aren't one column's value.
                $settings = MetaParam::where('main_meta_id', $settingsMeta->id)->whereNull('parent_id')->get()->keyBy('field_path');
                MetaParamMap::where('meta_map_id', $link->id)->delete();
                foreach ($view['map'] as $key => $field) {
                    if ($field === null || $field === '') {
                        continue;
                    }
                    $setting = $settings->get((string) $key);
                    $column = $columns->get($field);
                    abort_unless($setting, 422, __('The :widget widget has no setting ":key".', ['widget' => $widget->name, 'key' => $key]));
                    abort_unless($column, 422, __('This grid has no column ":field".', ['field' => $field]));
                    MetaParamMap::create(['meta_map_id' => $link->id, 'src_param_id' => $column->id, 'trg_param_id' => $setting->id]);
                }
            }
            MetaMetaMap::whereIn('id', $existing->keys()->diff($kept))->delete();
        });

        return response()->json($this->views($meta));
    }

    /** @return Collection<int, MetaMetaMap> */
    private function links(Meta $meta)
    {
        return MetaMetaMap::where('src_meta_id', $meta->id)->whereNull('src_param_id')->where('type', self::TYPE)->orderBy('id')->get();
    }

    /** @return list<array{id: int, widget: Widget, map: array<string, string>}> */
    private function views(Meta $meta): array
    {
        $links = $this->links($meta);
        $settingsMetas = Meta::with('widget.settingsMeta.params')->whereIn('id', $links->pluck('trg_meta_id'))->get()->keyBy('id');
        $pairs = MetaParamMap::with(['sourceParam:id,field_path', 'targetParam:id,field_path'])->whereIn('meta_map_id', $links->pluck('id'))->get()->groupBy('meta_map_id');

        return $links->map(function (MetaMetaMap $link) use ($settingsMetas, $pairs) {
            $widget = $settingsMetas->get($link->trg_meta_id)?->widget;
            if (! $widget) {
                return null;
            }
            $map = [];
            foreach ($pairs->get($link->id) ?? [] as $pair) {
                if ($pair->targetParam && $pair->sourceParam) {
                    $map[$pair->targetParam->field_path] = $pair->sourceParam->field_path;
                }
            }

            return ['id' => $link->id, 'widget' => $widget, 'map' => (object) $map];
        })->filter()->values()->all();
    }
}
