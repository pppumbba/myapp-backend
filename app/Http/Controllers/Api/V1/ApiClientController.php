<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ApiWebhook;
use App\Models\Meta;
use App\Models\PersonalAccessToken;
use App\Support\Access;
use App\Support\ApiClients;
use App\Support\CustomerSchema;
use App\Support\Webhooks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Administrators' API keys (ApiClients) for the current customer: making one shows its secret
 * once; changing one changes its name and scopes; removing one stops it at once, with its webhooks.
 */
class ApiClientController extends Controller
{
    /** GET /api/api-clients: the customer's keys, each with its webhooks. */
    public function index(Request $request): JsonResponse
    {
        Access::requireAdmin($request->user());
        $keys = $this->keys()->get();
        $hooks = ApiWebhook::whereIn('token_id', $keys->pluck('id'))->orderBy('id')->get()->groupBy('token_id');

        return response()->json(['data' => $keys->map(fn (PersonalAccessToken $token) => ApiClients::present($token) + [
            'webhooks' => ($hooks->get($token->id) ?? collect())->map(fn (ApiWebhook $hook) => Webhooks::present($hook))->values(),
        ])->values()]);
    }

    /** POST /api/api-clients {name, scopes: [{meta_id, read, write}]}: the answer holds the key, once. */
    public function store(Request $request): JsonResponse
    {
        Access::requireAdmin($request->user());
        $data = $this->validated($request, true);
        $made = ApiClients::create($request->user(), CustomerSchema::current(), $data['name'], $data['scopes']);

        return response()->json(ApiClients::present($made['token']) + ['key' => $made['plain_text']], 201);
    }

    /** PUT /api/api-clients/{id} {name?, scopes?} */
    public function update(Request $request, int $client): JsonResponse
    {
        Access::requireAdmin($request->user());
        $token = $this->find($client);
        $data = $this->validated($request, false);
        if (isset($data['name'])) {
            $token->name = $data['name'];
        }
        if (isset($data['scopes'])) {
            $token->abilities = ApiClients::abilities($data['scopes']);
        }
        $token->save();

        return response()->json(ApiClients::present($token));
    }

    /** DELETE /api/api-clients/{id}: the key stops working, and its webhooks go with it. */
    public function destroy(Request $request, int $client): JsonResponse
    {
        Access::requireAdmin($request->user());
        $token = $this->find($client);
        DB::connection('main')->transaction(function () use ($token) {
            ApiWebhook::where('token_id', $token->id)->delete();
            $token->delete();
        });

        return response()->json(null, 204);
    }

    /** The current customer's API keys. */
    private function keys(): mixed
    {
        return PersonalAccessToken::where('customer_id', CustomerSchema::current()?->id)
            ->where('abilities', 'like', '%"'.ApiClients::ABILITY.'"%')->orderBy('id');
    }

    private function find(int $id): PersonalAccessToken
    {
        $token = $this->keys()->find($id);
        abort_unless($token && ApiClients::isClient($token), 404, 'API key not found.');

        return $token;
    }

    /** @return array{name?: string, scopes?: list<array{meta_id: int, read?: bool, write?: bool}>} */
    private function validated(Request $request, bool $creating): array
    {
        $need = $creating ? 'required' : 'sometimes';
        $data = $request->validate([
            'name' => [$need, 'string', 'max:100'],
            'scopes' => [$need, 'array', 'min:1'],
            'scopes.*.meta_id' => ['required', 'integer'],
            'scopes.*.read' => ['sometimes', 'boolean'],
            'scopes.*.write' => ['sometimes', 'boolean'],
        ]);
        if (isset($data['scopes'])) {
            $ids = array_map(fn (array $s) => (int) $s['meta_id'], $data['scopes']);
            $found = Meta::whereIn('id', $ids)->whereHas('type', fn ($q) => $q->whereIn('code', ApiClients::RESOURCE_TYPES))->pluck('id')->all();
            $missing = array_diff($ids, $found);
            if ($missing !== []) {
                throw ValidationException::withMessages(['scopes' => __('Only grids and forms can be shared with other apps.')]);
            }
        }

        return $data;
    }
}
