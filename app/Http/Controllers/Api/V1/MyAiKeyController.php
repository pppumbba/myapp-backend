<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\UserIntegration;
use App\Support\AiKey;
use App\Support\Integrations\Claude;
use App\Support\Integrations\OpenAiCompatible;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * The signed-in person's own AI key for the assistant (user_integrations: provider claude or
 * openai_compatible, one at a time). It is checked with the AI's server before it is kept, never
 * shown again (only its last four characters), and used before the company's key.
 */
class MyAiKeyController extends Controller
{
    /** GET /user/ai — their key (without the key itself), and whose key the assistant uses for them. */
    public function show(Request $request): JsonResponse
    {
        return response()->json($this->state($request));
    }

    /**
     * PUT /user/ai {provider, api_key?, base_url?, model?} — an empty api_key keeps the one they
     * have for the same provider (to change only the model or address).
     */
    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'provider' => ['required', Rule::in(AiKey::PROVIDERS)],
            'api_key' => ['nullable', 'string', 'max:300'],
            'base_url' => ['nullable', 'string', 'max:500'],
            'model' => ['nullable', 'string', 'max:200'],
        ]);
        $current = $this->mine($request);
        $key = trim((string) ($data['api_key'] ?? '')) ?: ($current?->provider === $data['provider'] ? $current->secret('api_key') : null);

        $settings = [];
        try {
            if ($data['provider'] === 'claude') {
                throw_unless($key, ValidationException::withMessages(['api_key' => __('Fill in the API key.')]));
                Claude::verify($key);
            } else {
                $baseUrl = rtrim(trim((string) ($data['base_url'] ?? '')), '/');
                $model = trim((string) ($data['model'] ?? ''));
                // A person's own key: only a public https server, never one inside the network.
                if ($problem = OpenAiCompatible::urlProblem($baseUrl, allowPrivate: false)) {
                    throw ValidationException::withMessages(['base_url' => $problem]);
                }
                throw_if($model === '', ValidationException::withMessages(['model' => __('Fill in the model.')]));
                OpenAiCompatible::verify($baseUrl, $key, $model);
                $settings = ['base_url' => $baseUrl, 'model' => $model];
            }
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['api_key' => $e->getMessage()]);
        }

        UserIntegration::where('user_id', $request->user()->id)->whereIn('provider', AiKey::PROVIDERS)->where('provider', '!=', $data['provider'])->delete();
        $row = UserIntegration::firstOrNew(['user_id' => $request->user()->id, 'provider' => $data['provider']]);
        $row->fill(['secrets' => ['api_key' => $key], 'settings' => [...$settings, 'last4' => $key ? substr($key, -4) : null]])->save();
        $row->used();

        return response()->json($this->state($request));
    }

    /** DELETE /user/ai — back to the company's key (or the platform's). */
    public function destroy(Request $request): Response
    {
        UserIntegration::where('user_id', $request->user()->id)->whereIn('provider', AiKey::PROVIDERS)->delete();

        return response()->noContent();
    }

    private function mine(Request $request): ?UserIntegration
    {
        return UserIntegration::where('user_id', $request->user()->id)->whereIn('provider', AiKey::PROVIDERS)->latest('id')->first();
    }

    /** @return array{mine: ?array<string, mixed>, uses: ?array{source: string, provider: string, model: ?string}} */
    private function state(Request $request): array
    {
        $row = $this->mine($request);
        $uses = AiKey::for($request->user());

        return [
            'mine' => $row ? [
                'provider' => $row->provider,
                'base_url' => $row->settings['base_url'] ?? null,
                'model' => $row->settings['model'] ?? null,
                'last4' => $row->settings['last4'] ?? null,
                'last_used_at' => $row->last_used_at?->toIso8601String(),
                'last_error' => $row->last_error,
            ] : null,
            // Whose key and which AI; null: the assistant is off for them.
            'uses' => $uses ? ['source' => $uses->source, 'provider' => $uses->provider, 'model' => $uses->model] : null,
        ];
    }
}
