<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Integration;
use App\Support\Access;
use App\Support\Integrations\Integrations;
use App\Support\Integrations\Provider;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The company's integrations (App\Support\Integrations), for its admins only. Secrets are written
 * but never read back: an empty secret in an update keeps the one stored.
 */
class IntegrationsController extends Controller
{
    /** GET /integrations — the providers there are, and the company's integrations. */
    public function index(Request $request): JsonResponse
    {
        Access::requireAdmin($request->user());

        return response()->json([
            'providers' => array_values(array_map(fn (Provider $p) => $p->toApi(), Integrations::providers())),
            'integrations' => Integration::orderBy('id')->get()->map->toApi()->values(),
        ]);
    }

    /**
     * GET /integrations/chats — the chat integrations that are switched on, for builders picking
     * where a notification also posts. Names only: no settings, no secrets.
     */
    public function chats(Request $request): JsonResponse
    {
        Access::requireBuilder($request->user());
        $keys = collect(Integrations::providers())->filter(fn (Provider $p) => $p->kind() === 'chat')->keys()->all();

        return response()->json(Integration::whereIn('provider', $keys)->where('is_active', true)->orderBy('id')->get()
            ->map(fn (Integration $i) => ['id' => $i->id, 'name' => $i->name, 'provider' => $i->provider])->values());
    }

    /** POST /integrations {provider, name?, is_active?, settings, secrets} */
    public function store(Request $request): JsonResponse
    {
        Access::requireAdmin($request->user());
        $request->validate(['provider' => ['required', 'string', Rule::in(array_keys(Integrations::providers()))]]);
        $provider = Integrations::provider($request->string('provider'));
        [$settings, $secrets] = $this->fields($request, $provider, null);

        $integration = Integration::create([
            'provider' => $provider->key(),
            'name' => $request->string('name')->trim()->value() ?: $provider->label(),
            'is_active' => $request->boolean('is_active', true),
            'settings' => $settings,
            'secrets' => $secrets,
            'created_by' => $request->user()->id,
        ]);

        return response()->json($integration->toApi(), 201);
    }

    /** PUT /integrations/{integration} {name?, is_active?, settings?, secrets?} */
    public function update(Request $request, Integration $integration): JsonResponse
    {
        Access::requireAdmin($request->user());
        $request->validate(['name' => ['sometimes', 'string', 'max:255'], 'is_active' => ['sometimes', 'boolean']]);
        $provider = $integration->provider();
        abort_unless($provider, 422, __('This kind of integration is no longer offered.'));
        if ($request->hasAny(['settings', 'secrets'])) {
            [$settings, $secrets] = $this->fields($request, $provider, $integration);
            $integration->settings = $settings;
            $integration->secrets = $secrets;
        }
        if ($request->has('name')) {
            $integration->name = $request->string('name')->trim()->value() ?: $provider->label();
        }
        if ($request->has('is_active')) {
            $integration->is_active = $request->boolean('is_active');
        }
        $integration->save();

        return response()->json($integration->toApi());
    }

    /** DELETE /integrations/{integration} */
    public function destroy(Request $request, Integration $integration): JsonResponse
    {
        Access::requireAdmin($request->user());
        $integration->delete();

        return response()->json(null, 204);
    }

    /**
     * POST /integrations/{integration}/test {to?} — tries it for real. A failure answers 422 with the
     * service's own message, and is kept as the integration's last error.
     */
    public function test(Request $request, Integration $integration): JsonResponse
    {
        Access::requireAdmin($request->user());
        $provider = $integration->provider();
        abort_unless($provider, 422, __('This kind of integration is no longer offered.'));
        $to = $request->string('to')->trim()->value() ?: null;
        if (($provider->testTo()['required'] ?? false) && $to === null) {
            throw ValidationException::withMessages(['to' => __('Fill in where to send the test.')]);
        }
        try {
            $message = $integration->track(fn () => $provider->test($integration, $to));
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage(), 'integration' => $integration->fresh()->toApi()], 422);
        }

        return response()->json(['message' => $message, 'integration' => $integration->fresh()->toApi()]);
    }

    /**
     * The settings and secrets in the request, checked against the provider's fields. A secret left
     * empty keeps the stored one; required fields must end up filled in.
     *
     * @return array{0: array<string, string|null>, 1: array<string, string|null>}
     */
    private function fields(Request $request, Provider $provider, ?Integration $current): array
    {
        $given = (array) $request->input('settings', []);
        $givenSecrets = (array) $request->input('secrets', []);
        $settings = [];
        $secrets = [];
        $errors = [];
        foreach ($provider->fields() as $field) {
            $key = $field['key'];
            if ($field['type'] === 'secret') {
                $value = trim((string) ($givenSecrets[$key] ?? ''));
                $secrets[$key] = $value !== '' ? $value : $current?->secret($key);
                $filled = $secrets[$key] !== null;
            } else {
                $value = array_key_exists($key, $given) ? trim((string) $given[$key]) : (string) ($current?->settings[$key] ?? '');
                if ($value === '' && isset($field['default'])) {
                    $value = $field['default'];
                }
                if ($value !== '' && $field['type'] === 'select' && ! in_array($value, $field['options'] ?? [], true)) {
                    $errors["settings.{$key}"] = __(':field must be one of: :options.', ['field' => $field['label'], 'options' => implode(', ', $field['options'] ?? [])]);
                }
                if ($value !== '' && $field['type'] === 'number' && ! ctype_digit($value)) {
                    $errors["settings.{$key}"] = __(':field must be a whole number.', ['field' => $field['label']]);
                }
                $settings[$key] = $value === '' ? null : mb_substr($value, 0, 4000);
                $filled = $settings[$key] !== null;
            }
            if (($field['required'] ?? false) && ! $filled) {
                $errors[($field['type'] === 'secret' ? 'secrets.' : 'settings.').$key] = __(':field is required.', ['field' => $field['label']]);
            }
        }
        foreach ($provider->keptSecrets() as $key) {
            $secrets[$key] = $current?->secret($key);
        }
        if ($errors === []) {
            [$settings, $errors] = $provider->check($settings, $secrets);
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [$settings, $secrets];
    }
}
