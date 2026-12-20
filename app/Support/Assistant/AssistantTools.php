<?php

namespace App\Support\Assistant;

use App\Http\Controllers\Api\V1\ChatController;
use App\Http\Controllers\Api\V1\MetaDataController;
use App\Http\Controllers\Api\V1\WorkflowController;
use App\Models\Meta;
use App\Models\MetaAction;
use App\Models\MetaParam;
use App\Models\User;
use App\Support\Access;
use App\Support\GridReuse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * What the AI assistant may do, always as the signed-in user: read tools answer from the same
 * code the screens use (so the same permission checks apply). Action tools only offer the user a
 * button: open an app, a screen, the meta editor or a chat, or confirm a change it prepared (add,
 * change or delete a record, move it to another status). Nothing here changes data: a confirmed
 * change is sent by the user's own page to the usual endpoint, which checks it all again.
 */
class AssistantTools
{
    /** Rows a query hands the model at most, and how long a value may be before it is cut. */
    private const MAX_ROWS = 50;

    private const MAX_VALUE = 300;

    /** A tool result longer than this is cut, so one wide grid can't flood the conversation. */
    private const MAX_RESULT = 24000;

    /**
     * Buttons offered this turn: navigate/chat/direct_chat open something; change is a prepared
     * write (method, path and body for the API) that runs only when the user confirms it.
     *
     * @var list<array{type: string, label: string, href?: string, chat_id?: int, user_id?: int, method?: string, path?: string, body?: array<string, mixed>, summary?: string, fields?: list<array{label: string, value: string}>, danger?: bool}>
     */
    public array $actions = [];

    public function __construct(private readonly User $user) {}

    /** The tool definitions sent to the model (the SDK's camelCase keys). */
    public static function definitions(): array
    {
        $tool = fn (string $name, string $description, array $properties = [], array $required = []) => [
            'name' => $name,
            'description' => $description,
            'inputSchema' => ['type' => 'object', 'properties' => (object) $properties, 'required' => $required, 'additionalProperties' => false],
            'strict' => true,
        ];
        $id = fn (string $what) => ['type' => 'integer', 'description' => $what];
        $pairs = fn (string $what) => ['type' => 'array', 'description' => $what, 'items' => [
            'type' => 'object', 'properties' => ['field' => ['type' => 'string'], 'value' => ['type' => 'string']], 'required' => ['field', 'value'], 'additionalProperties' => false,
        ]];
        $summary = ['type' => 'string', 'description' => 'One short sentence, in the user\'s language, saying what confirming will do.'];

        return [
            $tool('list_apps', 'Lists the apps the user can open: id, name, code and description.'),
            $tool('list_screens', "Lists an app's screens (its menu items the user may open): screen_id, meta_id, label, the menu group they sit in, and the meta type (datagrid, form, dashboard…).", ['app_id' => $id('The app id, from list_apps.')], ['app_id']),
            $tool('describe_data', "Describes the records behind a datagrid or form meta: its fields (field, label, type, required, the meta a lookup picks from, allowed options), which ones can filter, which filters are required before any rows come back, its detail lines (with the form meta of each), the forms that add / edit / delete its records, and its workflow_id when records move through statuses. Call it before query_data or any propose_* on a meta you haven't described yet.", ['meta_id' => $id('The meta id, e.g. a screen\'s meta_id.')], ['meta_id']),
            $tool('query_data', 'Reads records of a datagrid or form meta the user may see, exactly as its screen would show them. Returns rows (at most 50 per page), the total count and paging. Use filters for exact fields, search for text across the text criteria.', [
                'meta_id' => $id('The meta id.'),
                'search' => ['type' => 'string', 'description' => 'Text to look for in the text criteria; empty for none.'],
                'filters' => ['type' => 'array', 'description' => 'Field filters: text contains, dates on that day, others equal. Required filters (describe_data) must be given.', 'items' => [
                    'type' => 'object', 'properties' => ['field' => ['type' => 'string'], 'value' => ['type' => 'string']], 'required' => ['field', 'value'], 'additionalProperties' => false,
                ]],
                'sort' => ['type' => 'string', 'description' => 'A field to sort by; empty for the default order.'],
                'descending' => ['type' => 'boolean', 'description' => 'Sort from highest/newest.'],
                'page' => ['type' => 'integer', 'description' => 'Page number, from 1.'],
                'per_page' => ['type' => 'integer', 'description' => 'Rows per page, 1 to 50.'],
            ], ['meta_id', 'search', 'filters', 'sort', 'descending', 'page', 'per_page']),
            $tool('list_chats', "Lists the user's chats in the messenger: chat_id, name, direct or group, members and unread count."),
            $tool('find_people', 'Finds people in this company by name or email, to start a direct chat with: user_id, name, email.', ['query' => ['type' => 'string', 'description' => 'Part of a name or email.']], ['query']),
            $tool('open_app', 'Offers the user a button that opens an app.', ['app_id' => $id('The app id.')], ['app_id']),
            $tool('open_screen', "Offers the user a button that opens one of an app's screens.", ['app_id' => $id('The app id.'), 'screen_id' => $id('The screen_id from list_screens.')], ['app_id', 'screen_id']),
            $tool('open_meta_editor', 'Offers the user a button that opens a meta in the meta editor (only if they may change it).', ['meta_id' => $id('The meta id.')], ['meta_id']),
            $tool('open_chat', 'Offers the user a button that opens one of their chats in the messenger.', ['chat_id' => $id('The chat_id from list_chats.')], ['chat_id']),
            $tool('start_direct_chat', 'Offers the user a button that opens (or starts) their direct chat with a person.', ['user_id' => $id('The user_id from find_people.')], ['user_id']),
            $tool('get_record', 'Reads one record of a data meta by its key, with its detail lines: its current values before you propose a change.', ['meta_id' => $id('The meta id (a grid or form).'), 'record_id' => $id('The record\'s key (usually id).')], ['meta_id', 'record_id']),
            $tool('get_status', "Reads a record's workflow status and the moves it can make now: each transition's id, the status it leads to, and whether it is allowed (or why not).", ['workflow_id' => $id('The workflow_id from describe_data.'), 'record_id' => $id('The record id.'), 'grid_id' => $id('The grid the record was found in (some moves are offered only in certain grids).')], ['workflow_id', 'record_id', 'grid_id']),
            $tool('propose_create', 'Prepares a new record for the user to confirm (nothing is saved until they press Confirm). Use the add form from describe_data, and describe_data that form itself: its fields (and which are required) are what it saves; give every required field. Lookup fields take the picked record\'s id.', [
                'form_meta_id' => $id('The form that adds records (describe_data forms.add).'),
                'values' => $pairs('Field values: field from describe_data, value as text (numbers and dates as text, true/false for yes/no).'),
                'detail_lines' => ['type' => 'array', 'description' => 'Lines of its details (e.g. order lines); empty for none.', 'items' => [
                    'type' => 'object', 'properties' => [
                        'detail' => ['type' => 'string', 'description' => 'The detail field from describe_data details.'],
                        'rows' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['cells' => $pairs('One line\'s field values.')], 'required' => ['cells'], 'additionalProperties' => false]],
                    ], 'required' => ['detail', 'rows'], 'additionalProperties' => false,
                ]],
                'summary' => $summary,
            ], ['form_meta_id', 'values', 'detail_lines', 'summary']),
            $tool('propose_update', 'Prepares a change to a record for the user to confirm. Use the edit form (describe_data it for its fields). Give only the fields that change; the others keep their current values and its detail lines stay as they are.', [
                'form_meta_id' => $id('The form that edits records (describe_data forms.edit).'),
                'record_id' => $id('The record\'s key.'),
                'values' => $pairs('The fields that change, with their new values as text.'),
                'summary' => $summary,
            ], ['form_meta_id', 'record_id', 'values', 'summary']),
            $tool('propose_delete', 'Prepares deleting a record for the user to confirm. Only when the user asked to delete it.', [
                'form_meta_id' => $id('The form that deletes records (describe_data forms.delete).'),
                'record_id' => $id('The record\'s key.'),
                'summary' => $summary,
            ], ['form_meta_id', 'record_id', 'summary']),
            $tool('propose_status_change', 'Prepares moving a record to another workflow status for the user to confirm. Use a transition get_status says is allowed.', [
                'workflow_id' => $id('The workflow_id.'),
                'record_id' => $id('The record id.'),
                'transition_id' => $id('The transition id from get_status.'),
                'grid_id' => $id('The grid the record was found in.'),
                'summary' => $summary,
            ], ['workflow_id', 'record_id', 'transition_id', 'grid_id', 'summary']),
        ];
    }

    /** Runs one tool; the answer goes back to the model as text (JSON), errors included. */
    public function run(string $name, array $input): string
    {
        try {
            $result = match ($name) {
                'list_apps' => $this->apps(),
                'list_screens' => $this->screens((int) ($input['app_id'] ?? 0)),
                'describe_data' => $this->describe((int) ($input['meta_id'] ?? 0)),
                'query_data' => $this->query($input),
                'list_chats' => $this->chats(),
                'find_people' => $this->people((string) ($input['query'] ?? '')),
                'open_app', 'open_screen', 'open_meta_editor', 'open_chat', 'start_direct_chat' => $this->offer($name, $input),
                'get_record' => $this->record((int) ($input['meta_id'] ?? 0), (int) ($input['record_id'] ?? 0)),
                'get_status' => $this->status((int) ($input['workflow_id'] ?? 0), (int) ($input['record_id'] ?? 0), (int) ($input['grid_id'] ?? 0)),
                'propose_create' => $this->proposeCreate($input),
                'propose_update' => $this->proposeUpdate($input),
                'propose_delete' => $this->proposeDelete($input),
                'propose_status_change' => $this->proposeStatus($input),
                default => ['error' => "Unknown tool {$name}."],
            };
        } catch (HttpExceptionInterface $e) {
            $result = ['error' => $e->getMessage() ?: 'Not allowed.'];
        } catch (Throwable $e) {
            report($e);
            $result = ['error' => 'That could not be read.'];
        }
        $json = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{"error":"Unreadable result."}';

        return mb_strlen($json) > self::MAX_RESULT ? mb_substr($json, 0, self::MAX_RESULT).'… (cut: ask for fewer rows or columns)' : $json;
    }

    /** The app metas the user may view. */
    private function apps(): array
    {
        return Access::viewable(Meta::query(), $this->user)
            ->whereHas('type', fn ($q) => $q->where('code', 'app'))
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'label_name', 'description'])
            ->map(fn (Meta $m) => ['app_id' => $m->id, 'name' => $m->label_name ?: $m->name, 'code' => $m->code, 'description' => $m->description])
            ->all();
    }

    /** An app's menu items that open a screen the user may view, with their group's labels. */
    private function screens(int $appId): array
    {
        $app = $this->viewableMeta($appId);
        abort_unless($app->type?->code === 'app', 422, 'That meta is not an app.');
        $rows = MetaParam::where('main_meta_id', $app->id)->orderBy('order_number')->get();
        $metas = Meta::with('type:id,code')->whereIn('id', $rows->pluck('ref_meta_id')->filter())->get()->keyBy('id');

        $out = [];
        $walk = function (?int $parent, array $path) use (&$walk, &$out, $rows, $metas) {
            foreach ($rows->where('parent_id', $parent) as $p) {
                if (! $p->is_show) {
                    continue;
                }
                if ($p->ref_meta_id && Access::can($this->user, (int) $p->ref_meta_id, 'view')) {
                    $out[] = ['screen_id' => $p->id, 'meta_id' => (int) $p->ref_meta_id, 'label' => $p->label(), 'group' => implode(' / ', $path) ?: null, 'type' => $metas[$p->ref_meta_id]?->type?->code];
                }
                $walk($p->id, [...$path, $p->label()]);
            }
        };
        $walk(null, []);

        return $out;
    }

    /** The fields of a data meta the user may read records of. */
    private function describe(int $metaId): array
    {
        $meta = Meta::with('type:id,code')->find($metaId);
        // Records to read, or a form to add or change them with.
        abort_unless($meta && (Access::canReadRecords($this->user, $meta) || Access::can($this->user, $meta, 'create') || Access::can($this->user, $meta, 'edit')), 404, 'No such data, or the user may not read or change it.');
        $params = $this->paramsOf($meta);

        return array_filter([
            'meta_id' => $meta->id,
            'name' => $meta->label_name ?: $meta->name,
            'type' => $meta->type?->code,
            'key' => $params->firstWhere('is_primary', true)?->field_path ?? 'id',
            'fields' => $params
                ->filter(fn (MetaParam $p) => ! in_array($p->data_type, ['detail', 'subgrid', 'singlefile', 'multifile', 'document', 'gl'], true))
                ->map(fn (MetaParam $p) => array_filter([
                    'field' => $p->field_path,
                    'label' => $p->label(),
                    'type' => $p->data_type,
                    'required' => $p->is_required ? true : null,
                    'lookup_meta_id' => $p->ref_meta_id && $p->render_type === 'lookup' ? (int) $p->ref_meta_id : null,
                    'options' => is_array($p->json_config['options'] ?? null) ? $p->json_config['options'] : null,
                    'filter' => $p->is_criteria ? true : null,
                    'required_filter' => $p->is_mandatory_criteria ? true : null,
                ], fn ($v) => $v !== null))
                ->values()->all(),
            'details' => $params->where('data_type', 'detail')->filter(fn (MetaParam $p) => $p->ref_meta_id)
                ->map(fn (MetaParam $p) => ['detail' => $p->field_path, 'label' => $p->label(), 'form_meta_id' => (int) $p->ref_meta_id])
                ->values()->all() ?: null,
            'forms' => $this->formsOf($meta) ?: null,
            'workflow_id' => $this->workflowOf($meta),
        ], fn ($v) => $v !== null);
    }

    /** The meta's own params, or its origin's for a grid that reuses another. */
    private function paramsOf(Meta $meta): Collection
    {
        $origin = GridReuse::origin($meta);

        return $origin === $meta ? MetaParam::where('main_meta_id', $meta->id)->orderBy('order_number')->get() : GridReuse::params($meta);
    }

    /**
     * The forms that add, edit and delete this meta's records and the user may use: a grid's
     * buttons say which; a form is its own.
     *
     * @return array<string, int>
     */
    private function formsOf(Meta $meta): array
    {
        $forms = $meta->type?->code === 'form'
            ? ['add' => $meta->id, 'edit' => $meta->id, 'delete' => $meta->id]
            : MetaAction::where('grid_meta_id', $meta->id)->whereIn('action', ['add', 'edit', 'delete'])->whereNotNull('form_meta_id')
                ->pluck('form_meta_id', 'action')->map(fn ($id) => (int) $id)->all();
        $ability = ['add' => 'create', 'edit' => 'edit', 'delete' => 'delete'];

        return array_filter($forms, fn (int $id, string $action) => Access::can($this->user, $id, $ability[$action]), ARRAY_FILTER_USE_BOTH);
    }

    /** The workflow a grid's records move through: its ref_meta_id, through grids it reuses. */
    private function workflowOf(Meta $meta): ?int
    {
        $ref = $meta->ref_meta_id;
        for ($depth = 0; $ref && $depth <= 5; $depth++) {
            $next = Meta::with('type:id,code')->find($ref);
            if ($next?->type?->code === 'workflow') {
                return $next->id;
            }
            if ($next?->type?->code !== 'datagrid') {
                return null;
            }
            $ref = $next->ref_meta_id;
        }

        return null;
    }

    /** One record with its lines, as its form would open it. */
    private function record(int $metaId, int $recordId): array
    {
        $meta = Meta::with('type:id,code')->find($metaId);
        abort_unless($meta && (Access::canReadRecords($this->user, $meta) || Access::can($this->user, $meta, 'edit')), 404, 'No such data, or the user may not read it.');
        $row = $this->call(fn (Request $r) => app(MetaDataController::class)->show($r, $meta, (string) $recordId), "/api/metas/{$meta->id}/data/{$recordId}");

        return $this->trimRow($row);
    }

    /** A record's status and the moves out of it, as its status button shows them. */
    private function status(int $workflowId, int $recordId, int $gridId): array
    {
        $workflow = Meta::with('type:id,code')->find($workflowId);
        abort_unless($workflow?->type?->code === 'workflow', 404, 'No such workflow.');
        $state = $this->call(fn (Request $r) => app(WorkflowController::class)->record($r, $workflow, $recordId), "/api/workflows/{$workflow->id}/records/{$recordId}", array_filter(['source' => $gridId ?: null]));

        return [
            'status' => $state['status']['name'] ?? null,
            'transitions' => array_map(fn ($tr) => [
                'transition_id' => $tr['id'],
                'to' => $tr['next_status']['name'] ?? null,
                'allowed' => $tr['allowed'],
                'why_not' => $tr['reason'] ?? null,
            ], $state['transitions'] ?? []),
        ];
    }

    private function proposeCreate(array $input): array
    {
        $form = $this->writableForm((int) ($input['form_meta_id'] ?? 0), 'create');
        $body = $this->values($input['values'] ?? []);
        $fields = $this->shown($form, $body);
        foreach ((array) ($input['detail_lines'] ?? []) as $detail) {
            $field = (string) ($detail['detail'] ?? '');
            abort_unless(preg_match('/^[A-Za-z_]\w*$/', $field), 422, 'A detail field name is not valid.');
            $rows = array_map(fn ($row) => $this->values($row['cells'] ?? []), (array) ($detail['rows'] ?? []));
            $body[$field] = $rows;
            $fields[] = ['label' => $this->labelOf($form, $field), 'value' => trans_choice(':count line|:count lines', count($rows), ['count' => count($rows)])];
        }

        return $this->change([
            'label' => __('Add to :name', ['name' => $form->label_name ?: $form->name]),
            'method' => 'POST',
            'path' => "/metas/{$form->id}/data",
            'body' => $body,
            'fields' => $fields,
        ], $input);
    }

    private function proposeUpdate(array $input): array
    {
        $form = $this->writableForm((int) ($input['form_meta_id'] ?? 0), 'edit');
        $recordId = (int) ($input['record_id'] ?? 0);
        $changes = $this->values($input['values'] ?? []);
        abort_if($changes === [], 422, 'Give at least one field to change.');
        // Its current values, so the required fields stay filled; lines are left out, so they stay.
        $current = $this->call(fn (Request $r) => app(MetaDataController::class)->show($r, $form, (string) $recordId), "/api/metas/{$form->id}/data/{$recordId}");
        $columns = $this->paramsOf($form)->reject(fn (MetaParam $p) => in_array($p->data_type, ['detail', 'subgrid', 'singlefile', 'multifile', 'document', 'gl'], true))->pluck('field_path')->all();
        $body = array_merge(array_intersect_key(array_filter($current, fn ($v) => ! is_array($v)), array_flip($columns)), $changes);

        return $this->change([
            'label' => __('Change record :id', ['id' => $recordId]),
            'method' => 'PUT',
            'path' => "/metas/{$form->id}/data/{$recordId}",
            'body' => $body,
            'fields' => $this->shown($form, $changes),
        ], $input);
    }

    private function proposeDelete(array $input): array
    {
        $form = $this->writableForm((int) ($input['form_meta_id'] ?? 0), 'delete');
        $recordId = (int) ($input['record_id'] ?? 0);

        return $this->change([
            'label' => __('Delete record :id', ['id' => $recordId]),
            'method' => 'DELETE',
            'path' => "/metas/{$form->id}/data/{$recordId}",
            'body' => [],
            'fields' => [],
            'danger' => true,
        ], $input);
    }

    private function proposeStatus(array $input): array
    {
        $workflowId = (int) ($input['workflow_id'] ?? 0);
        $recordId = (int) ($input['record_id'] ?? 0);
        $gridId = (int) ($input['grid_id'] ?? 0);
        $state = $this->status($workflowId, $recordId, $gridId);
        $move = collect($state['transitions'])->firstWhere('transition_id', (int) ($input['transition_id'] ?? 0));
        abort_unless($move !== null, 422, 'That move is not possible from the record\'s status.');
        abort_unless($move['allowed'], 422, $move['why_not'] ?: 'That move is not allowed now.');

        return $this->change([
            'label' => __('Move to :status', ['status' => $move['to']]),
            'method' => 'POST',
            'path' => "/workflows/{$workflowId}/records/{$recordId}/move",
            'body' => array_filter(['transition_id' => $move['transition_id'], 'source_id' => $gridId ?: null]),
            'fields' => [['label' => __('Status'), 'value' => "{$state['status']} → {$move['to']}"]],
        ], $input);
    }

    /** Adds a prepared change for the user to confirm, and tells the model it waits on them. */
    private function change(array $action, array $input): array
    {
        $this->actions[] = ['type' => 'change', 'summary' => trim((string) ($input['summary'] ?? '')), 'danger' => false] + $action;

        return ['prepared' => true, 'note' => 'Shown to the user as a card with a Confirm button; nothing is saved until they confirm. The save itself checks the fields again.'];
    }

    /** A form the user may use for this ability (create, edit, delete). */
    private function writableForm(int $id, string $ability): Meta
    {
        $form = Meta::with('type:id,code')->find($id);
        abort_unless($form, 404, 'No such form.');
        abort_unless(in_array($form->type?->code, ['form', 'datagrid'], true), 422, 'Records are added and changed through a form.');
        Access::require($this->user, $form, $ability);

        return $form;
    }

    /**
     * Field values from the model's pairs, typed for the API: "true"/"false" become booleans, an
     * empty value null, the rest stays text (the save validates and converts it).
     *
     * @param  list<array{field?: string, value?: string}>  $pairs
     * @return array<string, mixed>
     */
    private function values(array $pairs): array
    {
        $out = [];
        foreach ($pairs as $pair) {
            $field = (string) ($pair['field'] ?? '');
            if (! preg_match('/^[A-Za-z_]\w*$/', $field)) {
                continue;
            }
            $value = trim((string) ($pair['value'] ?? ''));
            $out[$field] = match (strtolower($value)) {
                'true' => true,
                'false' => false,
                '' => null,
                default => $value,
            };
        }

        return $out;
    }

    /** What the card lists: each field's label and value. @return list<array{label: string, value: string}> */
    private function shown(Meta $form, array $values): array
    {
        return array_values(array_map(fn ($field) => [
            'label' => $this->labelOf($form, $field),
            'value' => is_bool($values[$field]) ? ($values[$field] ? __('Yes') : __('No')) : (string) ($values[$field] ?? '—'),
        ], array_keys($values)));
    }

    private function labelOf(Meta $form, string $field): string
    {
        return $this->paramsOf($form)->firstWhere('field_path', $field)?->label() ?? $field;
    }

    /** Records, through the grid's own data endpoint (its permissions, scopes and filters). */
    private function query(array $input): array
    {
        $meta = $this->readableMeta((int) ($input['meta_id'] ?? 0));
        $query = array_filter([
            'search' => trim((string) ($input['search'] ?? '')),
            'sort' => trim((string) ($input['sort'] ?? '')),
            'dir' => ! empty($input['descending']) ? 'desc' : null,
            'page' => max(1, (int) ($input['page'] ?? 1)),
            'per_page' => min(max((int) ($input['per_page'] ?? 20), 1), self::MAX_ROWS),
        ], fn ($v) => $v !== '' && $v !== null);
        foreach ((array) ($input['filters'] ?? []) as $f) {
            if (is_array($f) && isset($f['field']) && preg_match('/^[A-Za-z_]\w*$/', (string) $f['field'])) {
                $query['filter'][$f['field']] = (string) ($f['value'] ?? '');
            }
        }

        $page = $this->call(fn (Request $r) => app(MetaDataController::class)->index($r, $meta), "/api/metas/{$meta->id}/data", $query);

        return [
            'rows' => array_map(fn ($row) => $this->trimRow((array) $row), $page['data'] ?? []),
            'total' => $page['total'] ?? null,
            'page' => $page['current_page'] ?? 1,
            'last_page' => $page['last_page'] ?? 1,
            'missing_filters' => $page['missing_filters'] ?? null,
            'footer' => ! empty($page['footer']) ? $page['footer'] : null,
        ];
    }

    /** The user's chats, as the messenger lists them. */
    private function chats(): array
    {
        $poll = $this->call(fn (Request $r) => app(ChatController::class)->poll($r), '/api/chats/poll');

        return array_map(fn ($c) => [
            'chat_id' => $c['id'],
            'name' => $c['name'],
            'kind' => $c['type'],
            'members' => array_column($c['members'] ?? [], 'name'),
            'unread' => $c['unread'] ?? 0,
        ], $poll['chats'] ?? []);
    }

    /** People in this company, as the messenger's people search finds them. */
    private function people(string $q): array
    {
        $list = $this->call(fn (Request $r) => app(ChatController::class)->people($r), '/api/chats/people', ['q' => trim($q)]);

        return array_map(fn ($p) => ['user_id' => $p['id'], 'name' => $p['name'], 'email' => $p['email'] ?? null], $list);
    }

    /** Checks an action may be offered, then adds its button for the user to press. */
    private function offer(string $name, array $input): array
    {
        $action = match ($name) {
            'open_app' => (function () use ($input) {
                $app = $this->viewableMeta((int) ($input['app_id'] ?? 0));
                abort_unless($app->type?->code === 'app', 422, 'That meta is not an app.');

                return ['type' => 'navigate', 'label' => $app->label_name ?: $app->name, 'href' => "/run/{$app->id}"];
            })(),
            'open_screen' => (function () use ($input) {
                $appId = (int) ($input['app_id'] ?? 0);
                $screen = collect($this->screens($appId))->firstWhere('screen_id', (int) ($input['screen_id'] ?? 0));
                abort_unless($screen !== null, 404, 'That screen is not in this app, or the user may not open it.');

                return ['type' => 'navigate', 'label' => $screen['label'], 'href' => "/run/{$appId}?screen={$screen['screen_id']}"];
            })(),
            'open_meta_editor' => (function () use ($input) {
                $meta = $this->viewableMeta((int) ($input['meta_id'] ?? 0));
                abort_unless(Access::designs($this->user, $meta), 403, 'The user may not change this meta.');

                return ['type' => 'navigate', 'label' => __('Edit :name', ['name' => $meta->label_name ?: $meta->name]), 'href' => "/metas/{$meta->id}"];
            })(),
            'open_chat' => (function () use ($input) {
                $chat = collect($this->chats())->firstWhere('chat_id', (int) ($input['chat_id'] ?? 0));
                abort_unless($chat !== null, 404, 'That is not one of the user\'s chats.');

                return ['type' => 'chat', 'label' => $chat['name'], 'chat_id' => $chat['chat_id']];
            })(),
            'start_direct_chat' => (function () use ($input) {
                $person = User::inCurrentCustomer()->whereKey((int) ($input['user_id'] ?? 0))->first(['id', 'name']);
                abort_unless($person !== null && $person->id !== $this->user->id, 404, 'No such person in this company.');

                return ['type' => 'direct_chat', 'label' => $person->name, 'user_id' => $person->id];
            })(),
        };
        $this->actions[] = $action;

        return ['offered' => true, 'button' => $action['label'], 'note' => 'Shown to the user as a button; nothing has happened yet.'];
    }

    private function viewableMeta(int $id): Meta
    {
        $meta = Meta::with('type:id,code')->find($id);
        abort_unless($meta && Access::can($this->user, $meta, 'view'), 404, 'No such meta, or the user may not open it.');

        return $meta;
    }

    private function readableMeta(int $id): Meta
    {
        $meta = Meta::with('type:id,code')->find($id);
        abort_unless($meta && Access::canReadRecords($this->user, $meta), 404, 'No such data, or the user may not read it.');

        return $meta;
    }

    /** Calls a controller action with a GET request of the user's own, and decodes its JSON. */
    private function call(callable $action, string $path, array $query = []): array
    {
        $request = Request::create($path, 'GET', $query);
        $request->setUserResolver(fn () => $this->user);
        /** @var JsonResponse $response */
        $response = $action($request);

        return json_decode($response->getContent(), true) ?? [];
    }

    /** A row with long values cut and attached files reduced to their names. */
    private function trimRow(array $row): array
    {
        return collect($row)->map(function ($v) {
            if (is_array($v)) {
                $names = array_filter(array_map(fn ($f) => is_array($f) ? ($f['name'] ?? $f['file_name'] ?? null) : null, $v));

                return $names ? array_values($names) : (count($v) ? '['.count($v).' items]' : []);
            }

            return is_string($v) && mb_strlen($v) > self::MAX_VALUE ? mb_substr($v, 0, self::MAX_VALUE).'…' : $v;
        })->all();
    }
}
