<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Meta;
use App\Support\Access;
use App\Support\StageQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * POST /run {code, params} — what form scripts' run(code, params, field) calls.
 *
 * Runs the meta with that code the way the rest of the app does, as the signed-in user (or a
 * guest, on public metas), and answers {type, result}:
 *  - get: the first row its query finds with these :named params (an empty object when none);
 *  - form: saves a new record with these values, through all its checks and process flow, and
 *    gives the saved record;
 *  - stage_query: runs it with these params and gives {affected, statements}.
 * Each keeps its own permission check (view, create, edit).
 *
 * POST /run/rows {code, filter}: what fill(code, filter, detail, map) calls. Every row a datagrid
 * (or query) shows this user with these exact values (as scope[]), up to 1,000.
 *
 * GET /run/meta?code=…: what call(code, …) opens. The meta with that code ({id, name, type}), when
 * this user may open it.
 *
 * GET /run/config: what getConfig(code) reads. Every setting in the config tables, code => value,
 * for the signed-in user: their own value, else the value for everyone; a pick gives its value.
 */
class ScriptRunController extends Controller
{
    public const TYPES = ['get', 'form', 'stage_query'];

    public function run(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:255'],
            'params' => ['sometimes', 'array'],
        ]);
        $meta = Meta::with('type')->where('code', $data['code'])->where('is_active', true)->first();
        abort_unless($meta && Access::can($request->user(), $meta, 'view'), 404, __('There is no meta ":code" to run.', ['code' => $data['code']]));
        $type = $meta->type?->code;
        abort_unless(in_array($type, self::TYPES, true), 422, __('run() runs a get, a form or a stage query; ":code" is a :type.', ['code' => $meta->code, 'type' => $type ?? '?']));

        $params = array_map(fn ($v) => is_array($v) || is_object($v) ? $v : ($v === null ? null : (is_bool($v) ? (int) $v : (string) $v)), $data['params'] ?? []);
        $result = match ($type) {
            'get' => MetaDataController::fillAs($request->user(), $meta, $params),
            'form' => MetaDataController::storeAs($request->user(), $meta, $params),
            'stage_query' => StageQuery::run($meta, $params, $request->user()),
        };

        return response()->json(['type' => $type, 'result' => $result]);
    }

    public const ROW_TYPES = ['datagrid', 'query'];

    public function rows(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:255'],
            'filter' => ['sometimes', 'array'],
        ]);
        $meta = Meta::with('type')->where('code', $data['code'])->where('is_active', true)->first();
        abort_unless($meta && Access::can($request->user(), $meta, 'view'), 404, __('There is no meta ":code" to run.', ['code' => $data['code']]));
        $type = $meta->type?->code;
        abort_unless(in_array($type, self::ROW_TYPES, true), 422, __('fill() takes rows from a datagrid; ":code" is a :type.', ['code' => $meta->code, 'type' => $type ?? '?']));

        $scope = array_map(fn ($v) => is_bool($v) ? (int) $v : (is_scalar($v) ? (string) $v : null), $data['filter'] ?? []);

        return response()->json(['rows' => MetaDataController::rowsAs($request->user(), $meta, ['scope' => array_filter($scope, fn ($v) => $v !== null)], 1000)]);
    }

    public function meta(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:255']]);
        $meta = Meta::with('type')->where('code', $data['code'])->where('is_active', true)->first();
        abort_unless($meta && Access::can($request->user(), $meta, 'view'), 404, __('There is no meta ":code" to open.', ['code' => $data['code']]));

        return response()->json(['id' => $meta->id, 'name' => $meta->label_name ?: $meta->name, 'type' => $meta->type?->code]);
    }

    public function config(Request $request): JsonResponse
    {
        if (! Schema::hasTable('config') || ! $request->user()) {
            return response()->json((object) []);
        }
        $rows = DB::table('config as c')
            ->join('config_user_value as u', 'u.config_id', '=', 'c.id')
            ->leftJoin('config_value as v', fn ($join) => $join->on('v.id', '=', 'u.config_value_id')->on('v.config_id', '=', 'c.id'))
            ->where(fn ($q) => $q->whereNull('u.user_id')->orWhere('u.user_id', $request->user()->id))
            // Everyone's value first, so the person's own, read after it, wins.
            ->orderByRaw('CASE WHEN u.user_id IS NULL THEN 0 ELSE 1 END')->orderBy('u.id')
            ->get(['c.code', 'u.value', 'v.value as picked']);

        $values = [];
        foreach ($rows as $row) {
            $values[$row->code] = $row->picked ?? $row->value;
        }

        return response()->json((object) $values);
    }
}
