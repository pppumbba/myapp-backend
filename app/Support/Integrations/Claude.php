<?php

namespace App\Support\Integrations;

use App\Models\Integration;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The company's own Claude API key for the AI assistant: used for everyone in the company who
 * hasn't added their own key (App\Support\ClaudeKey), before the platform's ANTHROPIC_API_KEY.
 */
class Claude extends Provider
{
    public function key(): string
    {
        return 'claude';
    }

    public function kind(): string
    {
        return 'ai';
    }

    public function label(): string
    {
        return 'Claude';
    }

    public function description(): string
    {
        return 'Run the AI assistant on your company’s own Claude API key, for everyone who hasn’t added their own.';
    }

    public function fields(): array
    {
        return [
            ['key' => 'api_key', 'label' => 'API key', 'type' => 'secret', 'required' => true, 'placeholder' => 'sk-ant-…',
                'help' => 'Make one at console.anthropic.com → API keys. Usage is billed to that account.'],
        ];
    }

    public function test(Integration $integration, ?string $to): string
    {
        self::verify((string) $integration->secret('api_key'));

        return __('Claude accepted the key. The assistant now uses it.');
    }

    /**
     * Whether Anthropic accepts the key, by listing its models (costs nothing). Throws with
     * Anthropic's own message; the key itself is never part of it.
     */
    public static function verify(string $key): void
    {
        throw_if(trim($key) === '', RuntimeException::class, __('Fill in the API key.'));
        try {
            $response = Http::timeout(15)->withHeaders(['x-api-key' => trim($key), 'anthropic-version' => '2023-06-01'])
                ->acceptJson()->get('https://api.anthropic.com/v1/models', ['limit' => 1]);
        } catch (ConnectionException) {
            throw new RuntimeException(__('Claude could not be reached.'));
        }
        throw_unless($response->successful(), RuntimeException::class,
            'Claude: '.Str::limit($response->json('error.message') ?: (string) $response->status(), 200));
    }
}
