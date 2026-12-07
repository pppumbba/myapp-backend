<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Meta;
use App\Models\MetaPermission;
use App\Models\Role;
use App\Models\User;
use App\Models\WfmStatus;
use App\Models\WfmStatusPermission;
use App\Models\WfmTransition;
use App\Support\Access;
use App\Support\DbDialect;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * User management's lists across everything, for admins: who has which role, what each role may
 * do on each meta, and which statuses each role may move records into or see; and one person's
 * workspace (their roles and all that those let them do). Changes are made where they belong:
 * a person's roles here (UserController), a role's rights in its workspace or on the meta.
 */
class AccessListController extends Controller
{
    /** GET /access/user-roles?search=&role_id= — one row per person and role, by name. */
    public function userRoles(Request $request): JsonResponse
    {
        Access::requireAdmin($request->user());
        $roleId = $request->integer('role_id') ?: null;
        $search = trim((string) $request->query('search', ''));

        $pairs = DB::table('user_roles')->when($roleId, fn ($q) => $q->where('role_id', $roleId))->get(['user_id', 'role_id']);
        $people = User::inCurrentCustomer()->whereIn('id', $pairs->pluck('user_id')->unique())
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('name', DbDialect::like(), $this->like($search))->orWhere('email', DbDialect::like(), $this->like($search))))
            ->get(['id', 'name', 'email', 'avatar'])->keyBy('id');
        $roles = Role::whereIn('id', $pairs->pluck('role_id')->unique())->get(['id', 'code', 'name'])->keyBy('id');

        return response()->json($pairs
            ->filter(fn ($p) => isset($people[$p->user_id], $roles[$p->role_id]))
            ->map(fn ($p) => [
                'user' => $people[$p->user_id]->only(['id', 'name', 'email', 'avatar']),
                'role' => $roles[$p->role_id]->only(['id', 'code', 'name']),
            ])
            ->sortBy([fn ($a, $b) => strcasecmp($a['user']['name'], $b['user']['name']), fn ($a, $b) => strcasecmp($a['role']['name'], $b['role']['name'])])
            ->values());
    }

    /** GET /access/meta-permissions?search=&role_id=&type= — every role's rights on every meta that has rows. */
    public function metaPermissions(Request $request): JsonResponse
    {
        Access::requireAdmin($request->user());
        $roleId = $request->integer('role_id') ?: null;
        $type = trim((string) $request->query('type', ''));
        $search = trim((string) $request->query('search', ''));

        $rows = MetaPermission::when($roleId, fn ($q) => $q->where('role_id', $roleId))->get();
        $metas = Meta::with('type:id,code,name')->whereIn('id', $rows->pluck('meta_id')->unique())
            ->when($type !== '', fn ($q) => $q->whereHas('type', fn ($t) => $t->where('code', $type)))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('name', DbDialect::like(), $this->like($search))->orWhere('code', DbDialect::like(), $this->like($search))))
            ->get(['id', 'code', 'name', 'type_id'])->keyBy('id');
        $roles = Role::whereIn('id', $rows->pluck('role_id')->unique())->get(['id', 'code', 'name'])->keyBy('id');

        return response()->json($rows
            ->filter(fn (MetaPermission $p) => isset($metas[$p->meta_id], $roles[$p->role_id]))
            ->map(fn (MetaPermission $p) => [
                'meta' => $metas[$p->meta_id]->only(['id', 'code', 'name']) + ['type' => $metas[$p->meta_id]->type?->only(['code', 'name'])],
                'role' => $roles[$p->role_id]->only(['id', 'code', 'name']),
            ] + $this->abilities($p))
            ->sortBy([fn ($a, $b) => strcasecmp($a['meta']['name'], $b['meta']['name']), fn ($a, $b) => strcasecmp($a['role']['name'], $b['role']['name'])])
            ->values());
    }

    /** GET /access/status-permissions?role_id=&workflow_id= — every role's rights on every status that has rows. */
    public function statusPermissions(Request $request): JsonResponse
    {
        Access::requireAdmin($request->user());
        $roleId = $request->integer('role_id') ?: null;
        $workflowId = $request->integer('workflow_id') ?: null;

        $rows = WfmStatusPermission::when($roleId, fn ($q) => $q->where('role_id', $roleId))->get();
        $statuses = WfmStatus::whereIn('id', $rows->pluck('status_id')->unique())
            ->when($workflowId, fn ($q) => $q->where('workflow_meta_id', $workflowId))->get()->keyBy('id');
        $workflows = Meta::whereIn('id', $statuses->pluck('workflow_meta_id')->unique())->get(['id', 'code', 'name'])->keyBy('id');
        $roles = Role::whereIn('id', $rows->pluck('role_id')->unique())->get(['id', 'code', 'name'])->keyBy('id');

        return response()->json($rows
            ->filter(fn (WfmStatusPermission $p) => isset($statuses[$p->status_id], $roles[$p->role_id]) && isset($workflows[$statuses[$p->status_id]->workflow_meta_id]))
            ->map(function (WfmStatusPermission $p) use ($statuses, $workflows, $roles) {
                $status = $statuses[$p->status_id];

                return [
                    'workflow' => $workflows[$status->workflow_meta_id]->only(['id', 'code', 'name']),
                    'status' => $this->status($status),
                    'role' => $roles[$p->role_id]->only(['id', 'code', 'name']),
                    'can_enter' => (bool) $p->can_enter,
                    'can_see' => (bool) $p->can_see,
                ];
            })
            ->sortBy([fn ($a, $b) => strcasecmp($a['workflow']['name'], $b['workflow']['name']), fn ($a, $b) => $a['status']['id'] <=> $b['status']['id'], fn ($a, $b) => strcasecmp($a['role']['name'], $b['role']['name'])])
            ->values());
    }

    /**
     * GET /users/{user}/workspace — a person of this customer: their roles, and what those let
     * them do: each meta a role of theirs has rights on (the rights added up, and which roles give
     * them) and each status they may enter or see. Admins may do everything, so is_admin says so.
     */
    public function user(Request $request, User $user): JsonResponse
    {
        Access::requireAdmin($request->user());
        abort_unless(User::inCurrentCustomer()->whereKey($user->id)->exists(), 404, __('That person is not in this customer.'));

        $roles = $user->roles()->orderBy('name')->get(['roles.id', 'roles.code', 'roles.name']);
        $roleIds = $roles->pluck('id')->all();
        $roleName = $roles->pluck('name', 'id');

        $metaRows = MetaPermission::whereIn('role_id', $roleIds)->get()->groupBy('meta_id');
        $metas = Meta::with('type:id,code,name')->whereIn('id', $metaRows->keys())->orderBy('name')->get(['id', 'code', 'name', 'type_id']);

        $statusRows = WfmStatusPermission::whereIn('role_id', $roleIds)->get()->groupBy('status_id');
        $statuses = WfmStatus::whereIn('id', $statusRows->keys())->orderBy('id')->get();
        $workflows = Meta::whereIn('id', $statuses->pluck('workflow_meta_id')->unique())->get(['id', 'code', 'name'])->keyBy('id');

        return response()->json([
            'user' => $user->only(['id', 'name', 'email', 'avatar', 'created_at']),
            'is_admin' => $roles->contains('code', Role::ADMIN),
            'roles' => $roles->map(fn (Role $r) => $r->only(['id', 'code', 'name']))->values(),
            'metas' => $metas->map(function (Meta $m) use ($metaRows, $roleName) {
                $rows = $metaRows[$m->id];

                return [
                    'meta' => $m->only(['id', 'code', 'name']) + ['type' => $m->type?->only(['code', 'name'])],
                    'from' => $this->from($rows, $roleName),
                ] + $this->anyOf($rows, MetaPermission::ABILITIES);
            })->values(),
            'statuses' => $statuses->filter(fn (WfmStatus $s) => isset($workflows[$s->workflow_meta_id]))->map(function (WfmStatus $s) use ($statusRows, $workflows, $roleName) {
                $rows = $statusRows[$s->id];

                return [
                    'workflow' => $workflows[$s->workflow_meta_id]->only(['id', 'code', 'name']),
                    'status' => $this->status($s),
                    'from' => $this->from($rows, $roleName),
                    'can_enter' => $rows->contains(fn ($r) => (bool) $r->can_enter),
                    'can_see' => $rows->contains(fn ($r) => (bool) $r->can_see),
                ];
            })->values(),
        ]);
    }

    /**
     * GET /access/workflows?search= — every workflow: how many statuses and moves it has, the
     * grids that run on it, and the roles with rights on any of its statuses.
     */
    public function workflows(Request $request): JsonResponse
    {
        Access::requireAdmin($request->user());
        $search = trim((string) $request->query('search', ''));

        $workflows = Meta::whereHas('type', fn ($q) => $q->where('code', 'workflow'))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('name', DbDialect::like(), $this->like($search))->orWhere('code', DbDialect::like(), $this->like($search))))
            ->orderBy('name')->get(['id', 'code', 'name', 'description']);
        $ids = $workflows->pluck('id');
        $statuses = WfmStatus::whereIn('workflow_meta_id', $ids)->orderBy('id')->get(['id', 'workflow_meta_id', 'code', 'name', 'label_name', 'color'])->groupBy('workflow_meta_id');
        $moves = WfmTransition::whereIn('workflow_meta_id', $ids)->where('is_transition', true)->selectRaw('workflow_meta_id, count(*) as n')->groupBy('workflow_meta_id')->pluck('n', 'workflow_meta_id');
        $rights = WfmStatusPermission::whereIn('status_id', $statuses->flatten()->pluck('id'))->get(['status_id', 'role_id']);
        $roles = Role::whereIn('id', $rights->pluck('role_id')->unique())->pluck('name', 'id');
        $statusWorkflow = $statuses->flatten()->pluck('workflow_meta_id', 'id');

        return response()->json($workflows->map(fn (Meta $w) => [
            'id' => $w->id,
            'code' => $w->code,
            'name' => $w->name,
            'description' => $w->description,
            'statuses_count' => ($statuses[$w->id] ?? collect())->count(),
            // In order, for the list's strip of status colours.
            'statuses' => ($statuses[$w->id] ?? collect())->map(fn (WfmStatus $s) => $this->status($s))->values(),
            'transitions_count' => (int) ($moves[$w->id] ?? 0),
            'grids_count' => $this->gridsOf($w->id)->count(),
            'roles' => $rights->filter(fn ($r) => (int) ($statusWorkflow[$r->status_id] ?? 0) === $w->id)
                ->pluck('role_id')->unique()->map(fn ($id) => $roles[$id] ?? null)->filter()->sort()->values(),
        ])->values());
    }

    /**
     * GET /access/workflows/{meta}/workspace — one workflow: each status with every role's rights
     * on it (and whether it is open to everyone, no role having rows of the kind), its moves, and
     * the grids whose records move through it.
     */
    public function workflow(Request $request, Meta $meta): JsonResponse
    {
        Access::requireAdmin($request->user());
        abort_unless($meta->type?->code === 'workflow', 404, __('That is not a workflow.'));

        $statuses = WfmStatus::where('workflow_meta_id', $meta->id)->orderBy('id')->get();
        $rights = WfmStatusPermission::whereIn('status_id', $statuses->pluck('id'))->get()->groupBy('status_id');
        $roles = Role::whereIn('id', $rights->flatten()->pluck('role_id')->unique())->get(['id', 'code', 'name'])->keyBy('id');
        $names = $statuses->mapWithKeys(fn (WfmStatus $s) => [$s->id => $s->label_name ?: $s->name]);

        return response()->json([
            'workflow' => $meta->only(['id', 'code', 'name', 'description']),
            'statuses' => $statuses->map(function (WfmStatus $s) use ($rights, $roles) {
                $rows = $rights[$s->id] ?? collect();

                return $this->status($s) + [
                    'enter_open' => ! $rows->contains(fn ($r) => (bool) $r->can_enter),
                    'see_open' => ! $rows->contains(fn ($r) => (bool) $r->can_see),
                    'roles' => $rows->filter(fn ($r) => isset($roles[$r->role_id]))
                        ->map(fn ($r) => $roles[$r->role_id]->only(['id', 'code', 'name']) + ['can_enter' => (bool) $r->can_enter, 'can_see' => (bool) $r->can_see])
                        ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values(),
                ];
            })->values(),
            'transitions' => WfmTransition::where('workflow_meta_id', $meta->id)->where('is_transition', true)->orderBy('id')->get()
                ->map(fn (WfmTransition $t) => [
                    'id' => $t->id,
                    // None: the move a new record makes into its first status.
                    'from' => $t->prev_status_id ? ($names[$t->prev_status_id] ?? null) : null,
                    'to' => $names[$t->next_status_id] ?? null,
                    'criteria' => $t->criteria,
                ])->values(),
            'grids' => $this->gridsOf($meta->id)->map(fn (Meta $g) => $g->only(['id', 'code', 'name']))->values(),
        ]);
    }

    /** The grids that run on a workflow: those naming it, and grids reusing them (a few levels). */
    private function gridsOf(int $workflowId): Collection
    {
        $grids = collect();
        $refs = [$workflowId];
        for ($depth = 0; $refs && $depth < 5; $depth++) {
            $found = Meta::whereIn('ref_meta_id', $refs)->whereHas('type', fn ($q) => $q->where('code', 'datagrid'))->whereNotIn('id', $grids->pluck('id'))->orderBy('name')->get(['id', 'code', 'name']);
            $grids = $grids->merge($found);
            $refs = $found->pluck('id')->all();
        }

        return $grids->values();
    }

    /** @return array<string, bool> can_view … can_delete of one row */
    private function abilities(MetaPermission $p): array
    {
        return collect(MetaPermission::ABILITIES)->mapWithKeys(fn (string $a) => ["can_{$a}" => (bool) $p->{"can_{$a}"}])->all();
    }

    /** @return array<string, bool> each ability, true when any of the rows gives it */
    private function anyOf(Collection $rows, array $abilities): array
    {
        return collect($abilities)->mapWithKeys(fn (string $a) => ["can_{$a}" => $rows->contains(fn ($r) => (bool) $r->{"can_{$a}"})])->all();
    }

    /** @return list<string> the names of the roles these rows belong to */
    private function from(Collection $rows, Collection $roleName): array
    {
        return $rows->pluck('role_id')->unique()->map(fn ($id) => $roleName[$id] ?? null)->filter()->sort()->values()->all();
    }

    /** @return array{id: int, code: string, name: string, color: ?string} */
    private function status(WfmStatus $s): array
    {
        return ['id' => $s->id, 'code' => $s->code, 'name' => $s->label_name ?: $s->name, 'color' => $s->color];
    }

    private function like(string $text): string
    {
        return '%'.addcslashes($text, '%_\\').'%';
    }
}
