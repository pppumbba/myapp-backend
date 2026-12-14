<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Meta;
use App\Support\Access;
use App\Support\ChartQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The numbers behind chart metas (see ChartQuery for what json_config holds), and the
 * columns the chart builder can pick from.
 */
class ChartController extends Controller
{
    /**
     * GET /metas/{meta}/chart?from=&to=&filter[column]=value&dashboard=id&dash[column]=value — the
     * chart as saved; filter[] changes its filters' values; dash[] are the values of the dashboard's
     * own filters, applied when the chart's data has that column.
     */
    public function show(Request $request, Meta $meta): JsonResponse
    {
        Access::require($request->user(), $meta, 'view');
        $this->requireChart($meta);

        $filters = $request->query('filter');

        return response()->json(ChartQuery::run($meta, $meta->json_config ?? [], $request->user(), $request->query('from'), $request->query('to'), is_array($filters) ? $filters : [], $this->dashboardFilters($request)));
    }

    /**
     * The dashboard's filters with a value: its params marked is_criteria, field_path = the column.
     * Text matches part of the value; a lookup, a list, a number, a date or yes/no the whole value.
     *
     * @return list<array{column: string, op: string, value: string}>
     */
    private function dashboardFilters(Request $request): array
    {
        $values = $request->query('dash');
        if (! is_array($values) || ! $request->filled('dashboard')) {
            return [];
        }
        $dashboard = Meta::with('type')->find((int) $request->query('dashboard'));
        if (! $dashboard || $dashboard->type?->code !== 'dashboard') {
            return [];
        }
        Access::require($request->user(), $dashboard, 'view');

        $out = [];
        foreach ($dashboard->params()->where('is_criteria', true)->get() as $p) {
            $value = $values[$p->field_path] ?? null;
            if (! is_scalar($value) || (string) $value === '') {
                continue;
            }
            $whole = $p->is_select || $p->ref_meta_id || is_array($p->json_config['options'] ?? null) || ! in_array($p->data_type, ['string', 'text'], true);
            $out[] = ['column' => $p->field_path, 'op' => $whole ? '=' : 'contains', 'value' => (string) $value];
        }

        return $out;
    }

    /** POST /metas/{meta}/chart/preview {config, from, to} — its builder tries a config before saving it. */
    public function preview(Request $request, Meta $meta): JsonResponse
    {
        Access::requireDesign($request->user(), $meta);
        $this->requireChart($meta);
        $data = $request->validate([
            'config' => ['present', 'array'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        return response()->json(ChartQuery::run($meta, $data['config'], $request->user(), $data['from'] ?? null, $data['to'] ?? null));
    }

    /** GET /metas/{meta}/columns — what the chart's table or query offers, for the builder. */
    public function columns(Request $request, Meta $meta): JsonResponse
    {
        Access::requireDesign($request->user(), $meta);
        $this->requireChart($meta);

        return response()->json(ChartQuery::columns($meta, $request->user()));
    }

    private function requireChart(Meta $meta): void
    {
        $meta->loadMissing('type');
        abort_unless($meta->type?->code === 'chart', 422, 'Only chart metas draw charts.');
    }
}
