<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\DesignImport;
use App\Models\Integration;
use App\Models\Meta;
use App\Models\MetaParam;
use App\Support\Access;
use App\Support\Contents;
use App\Support\CustomerSchema;
use App\Support\DesignImports;
use App\Support\Integrations\Canva;
use App\Support\Integrations\Figma;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Figma and Canva (App\Support\DesignImports): the connections a builder picks from, a Figma
 * file's frames and Canva's designs and brand templates to choose, keeping one as a picture
 * (and refreshing it), a Figma frame as a drawing, a picture into a form's file field, a Canva
 * template filled from a record, Canva's sign-in (Connect), and the kept pictures themselves.
 */
class DesignImportsController extends Controller
{
    /** GET /design/connections — Figma and Canva connections switched on (builders). */
    public function connections(Request $request): JsonResponse
    {
        Access::requireBuilder($request->user());

        return response()->json(Integration::whereIn('provider', DesignImports::PROVIDERS)->where('is_active', true)->orderBy('id')->get(['id', 'name', 'provider'])
            ->map(fn (Integration $i) => ['id' => $i->id, 'name' => $i->name, 'provider' => $i->provider, 'connected' => $i->provider !== 'canva' || $i->secret('refresh_token') !== null]));
    }

    /** GET /design-imports?provider= — pictures kept so far, newest first. */
    public function index(Request $request): JsonResponse
    {
        Access::requireBuilder($request->user());

        return response()->json(DesignImport::query()
            ->when(in_array($request->query('provider'), DesignImports::PROVIDERS, true), fn ($q) => $q->where('provider', $request->query('provider')))
            ->orderByDesc('id')->limit(200)->get()->map->toApi());
    }

    /** POST /design/figma/frames {integration_id, link} — the file's frames; node_id: the frame the link points at. */
    public function frames(Request $request): JsonResponse
    {
        Access::requireBuilder($request->user());
        $data = $request->validate(['integration_id' => ['required', 'integer'], 'link' => ['required', 'string', 'max:2000']]);

        return $this->answer(function () use ($data) {
            $integration = DesignImports::integration((int) $data['integration_id'], 'figma');
            [$key, $node] = Figma::parseLink($data['link']);

            return ['file_key' => $key, 'node_id' => $node, ...$integration->provider()->frames($integration, $key)];
        });
    }

    /** GET /design/canva/{integration}/designs?query=&continuation= */
    public function designs(Request $request, int $integration): JsonResponse
    {
        Access::requireBuilder($request->user());

        return $this->answer(function () use ($request, $integration) {
            $i = DesignImports::integration($integration, 'canva');

            return $i->provider()->designs($i, Str::limit((string) $request->query('query', ''), 200, ''), $request->query('continuation'));
        });
    }

    /** GET /design/canva/{integration}/templates?continuation= */
    public function templates(Request $request, int $integration): JsonResponse
    {
        Access::requireBuilder($request->user());

        return $this->answer(function () use ($request, $integration) {
            $i = DesignImports::integration($integration, 'canva');

            return $i->provider()->templates($i, $request->query('continuation'));
        });
    }

    /** GET /design/canva/{integration}/templates/{template}/dataset — the template's fields: name => text|image. */
    public function dataset(Request $request, int $integration, string $template): JsonResponse
    {
        Access::requireBuilder($request->user());

        return $this->answer(function () use ($integration, $template) {
            $i = DesignImports::integration($integration, 'canva');

            return (object) $i->provider()->dataset($i, $template);
        });
    }

    /** POST /design-imports {integration_id, source_key, source_node?, source_url?, name, format, scale?} */
    public function store(Request $request): JsonResponse
    {
        Access::requireBuilder($request->user());
        $data = $request->validate([
            'integration_id' => ['required', 'integer'],
            'source_key' => ['required', 'string', 'max:200', 'regex:/^[A-Za-z0-9_-]+$/'],
            'source_node' => ['nullable', 'string', 'max:200', 'regex:/^(\d+:\d+|\d{1,4})$/'],
            'source_url' => ['nullable', 'string', 'max:1000'],
            'name' => ['nullable', 'string', 'max:250'],
            'format' => ['required', 'in:png,jpg,pdf'],
            'scale' => ['nullable', 'numeric', 'min:0.5', 'max:4'],
        ]);

        return $this->answer(fn () => DesignImports::import(DesignImports::integration((int) $data['integration_id']), [...$data, 'name' => (string) ($data['name'] ?? '')], $request->user())->toApi(), 201);
    }

    /** POST /design-imports/{id}/refresh */
    public function refresh(Request $request, int $id): JsonResponse
    {
        Access::requireBuilder($request->user());

        return $this->answer(fn () => DesignImports::refresh(DesignImport::findOrFail($id))->toApi());
    }

    /** DELETE /design-imports/{id} — the copy goes; places showing it show nothing. */
    public function destroy(Request $request, int $id): JsonResponse
    {
        Access::requireBuilder($request->user());
        DesignImports::remove(DesignImport::findOrFail($id));

        return response()->json(null, 204);
    }

    /** POST /design/figma/drawing {integration_id, link} — the frame the link points at, as a drawing. */
    public function drawing(Request $request): JsonResponse
    {
        Access::requireBuilder($request->user());
        $data = $request->validate(['integration_id' => ['required', 'integer'], 'link' => ['required', 'string', 'max:2000'], 'node_id' => ['nullable', 'string', 'regex:/^\d+:\d+$/']]);

        return $this->answer(function () use ($data, $request) {
            [$key, $node] = Figma::parseLink($data['link']);
            $node = $data['node_id'] ?? $node;
            throw_unless($node, RuntimeException::class, __('Pick a frame, or paste the link of one (Copy link to selection in Figma).'));

            return ['drawing' => DesignImports::drawing(DesignImports::integration((int) $data['integration_id'], 'figma'), $key, $node, $request->user())];
        });
    }

    /** POST /metas/{meta}/files/design {param_id, design_import_id} — a kept picture as an upload for a file field. */
    public function toFile(Request $request, Meta $meta): JsonResponse
    {
        Access::requireBuilder($request->user());
        abort_unless(Access::can($request->user(), $meta, 'create') || Access::can($request->user(), $meta, 'edit'), 403, "You don't have permission to add files here.");
        $data = $request->validate(['param_id' => ['required', 'integer'], 'design_import_id' => ['required', 'integer']]);
        $param = MetaParam::where('main_meta_id', $meta->id)->whereIn('data_type', Contents::TYPES)->find($data['param_id']);
        abort_unless($param, 422, 'This field does not take files.');
        $import = DesignImport::findOrFail($data['design_import_id']);
        $name = Str::limit(Str::slug($import->name, ' ') ?: 'design', 200, '').'.'.$import->format;

        return response()->json(Contents::info(Contents::uploadBytes($param, DesignImports::bytes($import), $name, $import->format, $request->user())), 201);
    }

    /** POST /metas/{meta}/records/{id}/canva — fills the form's Canva template with the record. */
    public function fill(Request $request, Meta $meta, string $id): JsonResponse
    {
        Access::requireRecords($request->user(), $meta);
        abort_unless(Access::can($request->user(), $meta, 'edit'), 403, "You don't have permission to change this record.");

        return $this->answer(fn () => DesignImports::fill($meta, $id, $request->user()), 201);
    }

    /** POST /integrations/{integration}/connect — where to send the admin to sign in to Canva. */
    public function connect(Request $request, int $integration): JsonResponse
    {
        Access::requireAdmin($request->user());
        $i = Integration::where('provider', 'canva')->findOrFail($integration);
        $state = Str::random(48);
        $verifier = Str::random(96);
        Cache::put('canva_oauth:'.$state, ['customer' => CustomerSchema::current()?->code, 'integration' => $i->id, 'verifier' => $verifier], now()->addMinutes(15));

        return $this->answer(fn () => ['url' => $i->provider()->authorizeUrl($i, $state, $verifier)]);
    }

    /** GET /canva/callback?code=&state= — back from Canva: keeps the sign-in, then back to Integrations. */
    public function callback(Request $request): RedirectResponse
    {
        $back = fn (array $query) => redirect()->away(rtrim((string) config('app.frontend_url'), '/').'/admin/integrations?'.http_build_query($query));
        $pending = Cache::pull('canva_oauth:'.$request->query('state'));
        if (! is_array($pending)) {
            return $back(['connect_error' => __('That Canva sign-in expired. Press Connect to Canva again.')]);
        }
        if ($request->query('error') || ! $request->query('code')) {
            return $back(['connect_error' => __('Canva sign-in was cancelled: :reason', ['reason' => Str::limit((string) ($request->query('error_description') ?: $request->query('error') ?: '—'), 200)])]);
        }
        $customer = $pending['customer'] ? Customer::where('code', $pending['customer'])->first() : null;
        $run = function () use ($pending, $request) {
            $integration = Integration::where('provider', 'canva')->find($pending['integration']);
            throw_unless($integration, RuntimeException::class, __('That Canva connection was removed.'));
            /** @var Canva $canva */
            $canva = $integration->provider();

            return $canva->connect($integration, (string) $request->query('code'), (string) $pending['verifier']);
        };
        try {
            $customer ? CustomerSchema::run($customer, $run) : $run();
        } catch (RuntimeException $e) {
            return $back(['connect_error' => $e->getMessage()]);
        }

        return $back(['connected' => $pending['integration']]);
    }

    /** GET /design-images/{customer}/{uid} — a kept picture, for anyone with its random address. */
    public function show(string $customer, string $uid): Response
    {
        $company = Customer::where('code', $customer)->first();
        abort_unless($company, 404);
        $import = CustomerSchema::run($company, fn () => DesignImport::where('uid', $uid)->first());
        abort_unless($import && Storage::disk('local')->exists($import->path), 404);

        return Storage::disk('local')->response($import->path, Str::slug($import->name).'.'.$import->format, [
            'Content-Type' => $import->mime,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'public, max-age=300',
        ], 'inline');
    }

    /** Runs the work; the tool's own message comes back as a 422. */
    private function answer(callable $work, int $status = 200): JsonResponse
    {
        try {
            return response()->json($work(), $status);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }
}
