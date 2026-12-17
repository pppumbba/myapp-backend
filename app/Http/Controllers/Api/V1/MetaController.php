<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Meta;
use App\Models\MetaApp;
use App\Support\Access;
use App\Support\Builders;
use App\Support\MetaSettings;
use App\Support\MetaVersions;
use App\Support\StarterFields;
use App\Support\Translations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class MetaController extends Controller
{
    /** Columns that may hold a service's credentials; only admins see them. */
    private const SECRET_COLUMNS = ['service_headers', 'service_list_body'];

    /** GET /metas — every meta, with its type and how many rows it has. */
    public function index(Request $request): JsonResponse
    {
        $metas = Access::viewable(Meta::query(), $request->user())->with(['type:id,code,name', 'refMeta:id,code,name', 'widget:id,code,name,renderer,icon', 'links', 'notificationLink', 'tags', ...MetaSettings::RELATIONS])
            ->withCount('params')
            ->orderBy('name')
            ->get();

        return response()->json($metas);
    }

    /**
     * GET /metas/options — short list for dropdowns (ref_meta lookups).
     * Defined before the resource routes so "options" isn't read as an id.
     */
    public function options(Request $request): JsonResponse
    {
        $options = Access::viewable(Meta::query(), $request->user())->with('type:id,code')
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'type_id', 'created_by'])
            ->map(fn (Meta $m) => [
                'id' => $m->id,
                'code' => $m->code,
                'name' => $m->name,
                'type' => $m->type?->code,
                'created_by' => $m->created_by,
            ]);

        return response()->json($options);
    }

    /** POST /metas */
    public function store(Request $request): JsonResponse
    {
        Access::requireBuilder($request->user());
        $data = $this->validated($request);
        Builders::checkMeta($request->user(), $data);
        $data['created_by'] = $request->user()->id;
        $data['updated_by'] = $request->user()->id;

        $tagIds = $this->tagIds($data);

        $started = false;
        $meta = DB::transaction(function () use ($data, $tagIds, &$started) {
            $meta = Meta::create($data);
            if ($tagIds !== null) {
                $meta->tags()->sync($tagIds);
            }
            // A new calendar, gantt or map starts with the fields that place its records.
            $started = StarterFields::add($meta);

            return $meta;
        });
        // …and their table, when it isn't there yet (made outside the transaction: MySQL ends one on it).
        $madeTable = $started ? StarterFields::makeTable($meta) : null;

        return response()->json([
            ...$meta->load(['type', 'refMeta', 'widget', 'tags'])->makeVisible(self::SECRET_COLUMNS)->toArray(),
            'made_table' => $madeTable,
        ], 201);
    }

    /** GET /metas/{meta} */
    public function show(Request $request, Meta $meta): JsonResponse
    {
        Access::require($request->user(), $meta, 'view');
        $meta->load(['type', 'refMeta', 'widget', 'tags']);
        if ($request->boolean('translated')) {
            Translations::apply([$meta], 'metas');
        }

        return response()->json($request->user()?->isAdmin() ? $meta->makeVisible(self::SECRET_COLUMNS) : $meta);
    }

    /** PUT/PATCH /metas/{meta} */
    public function update(Request $request, Meta $meta): JsonResponse
    {
        Access::requireDesign($request->user(), $meta);
        // json_config_patch: keys laid over its json_config as it is now (the others kept), so
        // settings saved together, each with a few keys, leave each other's keys alone.
        $patch = $request->input('json_config_patch');
        if (is_array($patch) && ! $request->has('json_config')) {
            $request->merge(['json_config' => array_merge($meta->json_config ?? [], $patch)]);
        }
        $data = $this->validated($request, $meta);
        Builders::checkMeta($request->user(), $data, $meta);
        $data['updated_by'] = $request->user()->id;

        $tagIds = $this->tagIds($data);

        DB::transaction(function () use ($meta, $data, $tagIds) {
            $meta->update($data);
            if ($tagIds !== null) {
                $meta->tags()->sync($tagIds);
            }
        });

        return response()->json($meta->fresh()->load(['type', 'refMeta', 'widget', 'tags'])->makeVisible(self::SECRET_COLUMNS));
    }

    /**
     * PUT /metas/{meta}/tabs
     * A project's open tabs and the one in front, kept in json_config.tabs so the project opens
     * as it was left. Not a change to the meta's design, so no version is kept.
     */
    public function tabs(Request $request, Meta $meta): JsonResponse
    {
        Access::requireDesign($request->user(), $meta);
        abort_unless($meta->type?->code === 'project', 422, __('Only a project keeps open tabs.'));
        $data = $request->validate([
            'open' => ['present', 'array', 'max:100'],
            'open.*' => ['integer', 'distinct'],
            'active' => ['nullable', 'integer'],
        ]);

        // Rows of this project only.
        $rows = $meta->params()->whereIn('id', [...$data['open'], ...array_filter([$data['active'] ?? null])])->pluck('id')->all();
        $open = array_values(array_intersect($data['open'], $rows));
        $active = in_array($data['active'] ?? null, $rows, true) ? $data['active'] : null;

        $config = $meta->json_config ?? [];
        $config['tabs'] = ['open' => $open, 'active' => $active];
        $meta->forceFill(['json_config' => $config])->saveQuietly();

        return response()->json($config['tabs']);
    }

    /**
     * DELETE /metas/{meta}
     * Its params are removed (cascadeOnDelete). Metas that pointed at it lose the link (nullOnDelete).
     */
    public function destroy(Request $request, Meta $meta): JsonResponse
    {
        Access::requireDesign($request->user(), $meta);
        // Kept as a version, so the meta can be restored.
        MetaVersions::saveIfChanged($meta->id, $request->user(), 'Before deleting');
        $meta->delete();

        return response()->json(null, 204);
    }

    private function validated(Request $request, ?Meta $current = null): array
    {
        $data = $request->validate([
            'code' => [
                $current ? 'sometimes' : 'required', 'string', 'max:100',
                Rule::unique('metas', 'code')->ignore($current?->id),
            ],
            'name' => [$current ? 'sometimes' : 'required', 'string', 'max:255'],
            'label_name' => ['nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
            'is_log' => ['sometimes', 'boolean'],
            'is_public' => ['sometimes', 'boolean'],
            'is_open' => ['sometimes', 'boolean'],
            'type_id' => ['nullable', 'integer', Rule::exists('meta_types', 'id')->whereNull('parent_id')],
            'ref_meta_id' => ['nullable', 'integer', 'exists:metas,id'],
            // A widget meta's library entry (see Widget).
            'widget_id' => ['nullable', 'integer', 'exists:widgets,id'],
            'description' => ['nullable', 'string'],
            'table_name' => ['nullable', 'string', 'max:191'],
            'query_string' => ['nullable', 'string'],
            'load_expression_string' => ['nullable', 'string'],
            'event_expression_string' => ['nullable', 'string'],
            'before_save_expression_string' => ['nullable', 'string'],
            'after_save_expression_string' => ['nullable', 'string'],
            'var_fnc_expression_string' => ['nullable', 'string'],
            // An external service instead of a table (see ExternalService).
            'service_url' => ['nullable', 'string', 'max:2048', 'regex:/^(https?:\/\/|\{)/i'],
            'service_headers' => ['nullable', 'json'],
            'service_query' => ['nullable', 'json'],
            'service_list_body' => ['nullable', 'json'],
            'service_list_path' => ['nullable', 'string', 'max:255'],
            'service_total_path' => ['nullable', 'string', 'max:255'],
            'service_record_path' => ['nullable', 'string', 'max:255'],
            'service_update_method' => ['nullable', Rule::in(['PUT', 'PATCH', 'put', 'patch'])],
            'json_config' => ['nullable', 'array'],
            // What the meta is for; leaving it out keeps its tags.
            'tag_ids' => ['sometimes', 'array'],
            'tag_ids.*' => ['integer', 'distinct', 'exists:tags,id'],
        ]);

        // An app built into its own phone app (MobileController): the Android package id names it in
        // the store, so no two apps may share one. Checked apart, as nested rules would drop json_config's other keys.
        if (is_array($data['json_config'] ?? null) && array_key_exists('mobile', $data['json_config'])) {
            $request->validate([
                'json_config.mobile' => ['sometimes', 'nullable', 'array'],
                'json_config.mobile.enabled' => ['sometimes', 'boolean'],
                'json_config.mobile.name' => ['nullable', 'string', 'max:30'],
                'json_config.mobile.package_id' => [
                    'nullable', 'string', 'max:100', 'regex:/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$/',
                    function (string $attribute, mixed $value, \Closure $fail) use ($current) {
                        $taken = MetaApp::query()->when($current, fn ($q) => $q->where('meta_id', '<>', $current->id))
                            ->where('mobile->package_id', $value)->exists();
                        if ($taken) {
                            $fail(__('Another app already uses this package id.'));
                        }
                    },
                ],
                'json_config.mobile.color' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
                // Set by POST /metas/{meta}/mobile-icon; a save may only keep or clear it, never point elsewhere.
                'json_config.mobile.icon' => ['nullable', 'string', 'regex:'.MobileController::ICON_FILE, Rule::in(array_filter([$current ? MobileController::iconFile($current) : null]))],
            ]);
        }

        // Once a meta has a type it keeps it: its parts, settings and saved records are made for that
        // type. One with no type may be given one.
        if ($current?->type_id && array_key_exists('type_id', $data) && (int) $data['type_id'] !== (int) $current->type_id) {
            throw ValidationException::withMessages(['type_id' => __("A meta's type can't be changed once it is set.")]);
        }

        if (! empty($data['ref_meta_id']) && $current && (int) $data['ref_meta_id'] === $current->id) {
            abort(422, 'A meta cannot reference itself.');
        }

        return $data;
    }

    /**
     * Takes tag_ids out of the validated data: the tags to set, or null to keep them.
     *
     * @return list<int>|null
     */
    private function tagIds(array &$data): ?array
    {
        $ids = array_key_exists('tag_ids', $data) ? array_map('intval', $data['tag_ids'] ?? []) : null;
        unset($data['tag_ids']);

        return $ids;
    }
}
