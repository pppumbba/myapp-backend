<?php

namespace App\Support\Integrations;

use App\Models\Integration;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Any AI server that speaks OpenAI's chat completions API (OpenAI, Mistral, DeepSeek, Groq,
 * OpenRouter, Gemini's OpenAI endpoint, Ollama…) for the AI assistant, with the model named here.
 */
class OpenAiCompatible extends Provider
{
    public function key(): string
    {
        return 'openai_compatible';
    }

    public function kind(): string
    {
        return 'ai';
    }

    public function label(): string
    {
        return 'OpenAI-compatible AI';
    }

    public function description(): string
    {
        return 'Run the AI assistant on OpenAI, Mistral, DeepSeek, Groq, OpenRouter, Gemini, Ollama or any server with an OpenAI-style API.';
    }

    public function fields(): array
    {
        return [
            ['key' => 'base_url', 'label' => 'Server address', 'type' => 'text', 'required' => true, 'default' => 'https://api.openai.com/v1',
                'help' => 'The API address, ending in /v1 for most: https://api.openai.com/v1, https://api.mistral.ai/v1, https://openrouter.ai/api/v1, http://localhost:11434/v1 (Ollama)…'],
            ['key' => 'api_key', 'label' => 'API key', 'type' => 'secret', 'help' => 'Leave empty for a server that needs none, such as Ollama.'],
            ['key' => 'model', 'label' => 'Model', 'type' => 'text', 'required' => true, 'placeholder' => 'gpt-…',
                'help' => 'The model’s name as the server knows it. It must support tool (function) calling.'],
        ];
    }

    public function check(array $settings, array $secrets): array
    {
        // Admins set the company's: a server inside the network (Ollama) is allowed.
        if ($error = self::urlProblem((string) ($settings['base_url'] ?? ''), allowPrivate: true)) {
            return [$settings, ['settings.base_url' => $error]];
        }

        return [[...$settings, 'base_url' => rtrim(trim((string) $settings['base_url']), '/')], []];
    }

    public function test(Integration $integration, ?string $to): string
    {
        self::verify((string) $integration->setting('base_url'), $integration->secret('api_key'), (string) $integration->setting('model'));

        return __('The server accepted the key. The assistant now uses it.');
    }

    /**
     * Why the address can't be used, or null. Personal keys (allowPrivate false) must be https on
     * a public host, so nobody can make the server call addresses inside its own network.
     */
    public static function urlProblem(string $url, bool $allowPrivate): ?string
    {
        $parts = parse_url(trim($url));
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = $parts['host'] ?? '';
        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            return __('Enter the server’s address, starting with https://.');
        }
        if ($allowPrivate) {
            return null;
        }
        if ($scheme !== 'https') {
            return __('The address must start with https://.');
        }
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return __('That address is inside a private network. Only public servers can be used here.');
            }
        }

        return $ips === [] ? __('That server’s name could not be found.') : null;
    }

    /** Whether the server accepts the key, by listing its models (costs nothing); the server's own message when not. */
    public static function verify(string $baseUrl, ?string $key, string $model): void
    {
        throw_if(trim($model) === '', RuntimeException::class, __('Fill in the model.'));
        try {
            $response = self::http($key, 15)->get(rtrim($baseUrl, '/').'/models');
        } catch (ConnectionException) {
            throw new RuntimeException(__('The AI server could not be reached.'));
        }
        throw_unless($response->successful(), RuntimeException::class, self::error($response->json(), $response->status()));
    }

    /** A request to the server: its key as a bearer token (when it has one), no redirects followed. */
    public static function http(?string $key, int $timeout): PendingRequest
    {
        $http = Http::timeout($timeout)->acceptJson()->withoutRedirecting();

        return $key ? $http->withToken($key) : $http;
    }

    /** The server's own error message (OpenAI shape, or a bare string), never the key. */
    public static function error(mixed $body, int $status): string
    {
        $message = is_array($body) ? ($body['error']['message'] ?? (is_string($body['error'] ?? null) ? $body['error'] : null) ?? $body['message'] ?? null) : null;

        return 'AI: '.Str::limit(is_string($message) && $message !== '' ? $message : (string) $status, 200);
    }
}
