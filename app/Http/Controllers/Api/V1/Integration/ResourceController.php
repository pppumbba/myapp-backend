<?php

namespace App\Http\Controllers\Api\V1\Integration;

use App\Http\Controllers\Controller;
use App\Models\Meta;
use App\Models\PersonalAccessToken;
use App\Support\ApiClients;
use App\Support\OpenApi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The integration API's resources: the grids and forms an API key may use (ApiClients), their
 * fields, and the OpenAPI description of all of it for this key.
 */
class ResourceController extends Controller
{
    /** GET /api/v1/resources. */
    public function index(Request $request): JsonResponse
    {
        $token = $this->token($request);

        return response()->json(['data' => ApiClients::resources($token, $request->user())
            ->map(fn (Meta $meta) => $this->present($token, $meta))->values()]);
    }

    /** GET /api/v1/resources/{resource}: one resource with its fields. */
    public function show(Request $request, string $resource): JsonResponse
    {
        $token = $this->token($request);
        $meta = self::find($request, $resource);

        return response()->json($this->present($token, $meta) + ['fields' => OpenApi::fields($meta)]);
    }

    /** GET /api/v1/openapi.json. */
    public function openApi(Request $request): JsonResponse
    {
        return response()->json(OpenApi::document($this->token($request), $request->user(), url('/api/v1')), options: JSON_UNESCAPED_SLASHES);
    }

    /** The resource by name, when this key may read it; else 404, so other names stay hidden. */
    public static function find(Request $request, string $resource): Meta
    {
        $meta = ApiClients::resources($request->user()->currentAccessToken(), $request->user())
            ->first(fn (Meta $meta) => ApiClients::resourceName($meta) === $resource);
        abort_unless($meta, 404, 'Unknown resource.');

        return $meta;
    }

    /** @return array<string, mixed> */
    private function present(PersonalAccessToken $token, Meta $meta): array
    {
        return [
            'name' => ApiClients::resourceName($meta),
            'title' => $meta->name,
            'description' => $meta->description,
            'kind' => $meta->type?->code,
            'can_write' => ApiClients::canWrite($token, $meta->id),
        ];
    }

    private function token(Request $request): PersonalAccessToken
    {
        return $request->user()->currentAccessToken();
    }
}
