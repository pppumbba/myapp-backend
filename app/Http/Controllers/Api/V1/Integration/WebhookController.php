<?php

namespace App\Http\Controllers\Api\V1\Integration;

use App\Http\Controllers\Controller;
use App\Models\ApiWebhook;
use App\Models\Meta;
use App\Models\PersonalAccessToken;
use App\Support\ApiClients;
use App\Support\CustomerSchema;
use App\Support\Webhooks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * An API key's own webhooks: addresses told about changes to records of the resources it may
 * read (Webhooks). A new webhook's secret is shown once, in the answer that makes it.
 */
class WebhookController extends Controller
{
    /** GET /api/v1/webhooks */
    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => ApiWebhook::where('token_id', $this->token($request)->id)->orderBy('id')->get()
            ->map(fn (ApiWebhook $hook) => Webhooks::present($hook))]);
    }

    /** POST /api/v1/webhooks {url, events: [...], resources: [...]}. Sends a ping right away. */
    public function store(Request $request): JsonResponse
    {
        $token = $this->token($request);
        abort_if(ApiWebhook::where('token_id', $token->id)->count() >= (int) config('api.webhooks.max_per_client', 20), 422, 'This API key has as many webhooks as it may have.');
        $data = $this->validated($request, true);

        $secret = Webhooks::newSecret();
        $hook = ApiWebhook::create([
            'customer_id' => CustomerSchema::current()?->id,
            'token_id' => $token->id,
            'secret' => $secret,
            'is_active' => $data['is_active'] ?? true,
        ] + $data);
        if ($hook->is_active) {
            Webhooks::ping($hook);
        }

        return response()->json(Webhooks::present($hook) + ['secret' => $secret], 201);
    }

    /** PATCH /api/v1/webhooks/{id}. Switching it on again clears its failures. */
    public function update(Request $request, int $webhook): JsonResponse
    {
        $hook = $this->mine($request, $webhook);
        $data = $this->validated($request, false);
        if (($data['is_active'] ?? false) && ! $hook->is_active) {
            $data['failure_count'] = 0;
        }
        $hook->update($data);

        return response()->json(Webhooks::present($hook));
    }

    /** DELETE /api/v1/webhooks/{id} */
    public function destroy(Request $request, int $webhook): JsonResponse
    {
        $this->mine($request, $webhook)->delete();

        return response()->json(null, 204);
    }

    /** POST /api/v1/webhooks/{id}/ping: a test event. */
    public function ping(Request $request, int $webhook): JsonResponse
    {
        $hook = $this->mine($request, $webhook);
        abort_unless($hook->is_active, 422, 'This webhook is switched off.');
        Webhooks::ping($hook);

        return response()->json(['message' => 'A ping event is on its way.'], 202);
    }

    /**
     * The values sent, with resources turned into meta ids. Only resources this key may read.
     *
     * @return array<string, mixed>
     */
    private function validated(Request $request, bool $creating): array
    {
        $need = $creating ? 'required' : 'sometimes';
        $data = $request->validate([
            'url' => [$need, 'string', 'max:2048', 'url'],
            'events' => [$need, 'array', 'min:1'],
            'events.*' => ['string', Rule::in(ApiWebhook::EVENTS)],
            'resources' => [$need, 'array', 'min:1'],
            'resources.*' => ['string'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        if (isset($data['url']) && ! Webhooks::isSafeUrl($data['url'])) {
            throw ValidationException::withMessages(['url' => __('Use an https address on the public internet.')]);
        }
        if (isset($data['events'])) {
            $data['events'] = array_values(array_unique($data['events']));
        }
        if (isset($data['resources'])) {
            $readable = ApiClients::resources($this->token($request), $request->user())
                ->keyBy(fn (Meta $meta) => ApiClients::resourceName($meta));
            $unknown = array_diff($data['resources'], $readable->keys()->all());
            if ($unknown !== []) {
                throw ValidationException::withMessages(['resources' => __('This API key can\'t read: :names.', ['names' => implode(', ', $unknown)])]);
            }
            $data['meta_ids'] = collect($data['resources'])->map(fn (string $name) => $readable[$name]->id)->unique()->values()->all();
            unset($data['resources']);
        }

        return $data;
    }

    private function mine(Request $request, int $id): ApiWebhook
    {
        $hook = ApiWebhook::where('token_id', $this->token($request)->id)->find($id);
        abort_unless($hook, 404, 'Webhook not found.');

        return $hook;
    }

    private function token(Request $request): PersonalAccessToken
    {
        return $request->user()->currentAccessToken();
    }
}
