<?php

namespace App\Http\Controllers\Api\V1\Integration;

use App\Http\Controllers\Api\V1\MetaDataController;
use App\Http\Controllers\Controller;
use App\Models\Meta;
use App\Support\ApiClients;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A resource's records through the integration API. Each call runs through the app's own records
 * (MetaDataController) as the key's user, with the same permissions, validation, numbering,
 * workflows, logs, notifications and webhooks; the key's scopes decide which resources it may
 * read (read:{meta id}) and change (write:{meta id}).
 */
class RecordController extends Controller
{
    public function __construct(private MetaDataController $records) {}

    /** GET /api/v1/resources/{resource}/records?page=&per_page=&search=&sort=&dir=&filter[field]= */
    public function index(Request $request, string $resource): JsonResponse
    {
        $meta = ResourceController::find($request, $resource);
        $perPage = min(max((int) $request->query('per_page', 20), 1), (int) config('api.max_per_page', 100));
        $request->query->set('per_page', $perPage);
        $page = $this->records->index($request, $meta)->getData(true);

        return response()->json(array_filter([
            'data' => $page['data'] ?? [],
            'meta' => [
                'current_page' => (int) ($page['current_page'] ?? 1),
                'last_page' => (int) ($page['last_page'] ?? 1),
                'per_page' => (int) ($page['per_page'] ?? $perPage),
                'total' => (int) ($page['total'] ?? 0),
            ],
            'missing_filters' => $page['missing_filters'] ?? null,
        ], fn ($value) => $value !== null));
    }

    /** GET /api/v1/resources/{resource}/records/{id} */
    public function show(Request $request, string $resource, string $id): JsonResponse
    {
        return $this->records->show($request, ResourceController::find($request, $resource), $id);
    }

    /** POST /api/v1/resources/{resource}/records */
    public function store(Request $request, string $resource): JsonResponse
    {
        return $this->records->store($request, $this->writable($request, $resource));
    }

    /** PATCH /api/v1/resources/{resource}/records/{id}: only the fields sent change. */
    public function update(Request $request, string $resource, string $id): JsonResponse
    {
        return $this->records->update($request, $this->writable($request, $resource), $id);
    }

    /** DELETE /api/v1/resources/{resource}/records/{id} */
    public function destroy(Request $request, string $resource, string $id): JsonResponse
    {
        return $this->records->destroy($request, $this->writable($request, $resource), $id);
    }

    /** The resource, when this key may also change its records. */
    private function writable(Request $request, string $resource): Meta
    {
        $meta = ResourceController::find($request, $resource);
        abort_unless(ApiClients::canWrite($request->user()->currentAccessToken(), $meta->id), 403, 'This API key may only read this resource.');

        return $meta;
    }
}
