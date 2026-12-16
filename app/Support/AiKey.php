<?php

namespace App\Support;

use App\Models\Integration;
use App\Models\User;
use App\Models\UserIntegration;
use App\Support\Integrations\Integrations;

/**
 * Which AI the assistant runs on for a user, and on whose key: their own (user_integrations,
 * provider claude or openai_compatible), else their company's (an AI integration that is switched
 * on), else the platform's ANTHROPIC_API_KEY. The one picked is told how its use went.
 */
class AiKey
{
    /** The user_integrations / integrations providers that are AIs. */
    public const PROVIDERS = ['claude', 'openai_compatible'];

    /**
     * @param  string  $provider  claude or openai_compatible
     * @param  string  $source  user, company or platform: whose key it is
     * @param  ?string  $key  null only for an OpenAI-compatible server that needs none (e.g. Ollama)
     */
    public function __construct(
        public string $provider,
        public string $source,
        public ?string $key,
        public ?string $baseUrl = null,
        public ?string $model = null,
        private ?UserIntegration $mine = null,
        private ?Integration $company = null,
    ) {}

    public static function for(?User $user): ?self
    {
        $mine = $user ? UserIntegration::where('user_id', $user->id)->whereIn('provider', self::PROVIDERS)->latest('id')->first() : null;
        if ($mine && ($found = self::from($mine->provider, $mine->secret('api_key'), $mine->settings ?? [], 'user', mine: $mine))) {
            return $found;
        }
        $company = Integrations::active('ai');
        if ($company && ($found = self::from($company->provider, $company->secret('api_key'), $company->settings ?? [], 'company', company: $company))) {
            return $found;
        }
        $platform = config('services.anthropic.key');

        return filled($platform) ? new self('claude', 'platform', $platform) : null;
    }

    /** One owner's settings as a key, or null when they are incomplete. */
    private static function from(string $provider, ?string $key, array $settings, string $source, ?UserIntegration $mine = null, ?Integration $company = null): ?self
    {
        if ($provider === 'claude') {
            return $key ? new self('claude', $source, $key, mine: $mine, company: $company) : null;
        }
        $baseUrl = $settings['base_url'] ?? null;
        $model = $settings['model'] ?? null;

        return $provider === 'openai_compatible' && $baseUrl && $model ? new self($provider, $source, $key, rtrim($baseUrl, '/'), $model, $mine, $company) : null;
    }

    /** Keeps how the call went on the key's owner (no error: it worked). */
    public function used(?string $error = null): void
    {
        $this->mine?->used($error);
        $this->company?->forceFill($error === null
            ? ['last_used_at' => now(), 'last_error' => null, 'last_error_at' => null]
            : ['last_error' => mb_substr($error, 0, 1000), 'last_error_at' => now()])->saveQuietly();
    }

    /** What to tell the user when the key was refused: where to fix it. */
    public function refusedMessage(): string
    {
        return match ($this->source) {
            'user' => __('The AI refused your API key. Change it under Profile → AI assistant.'),
            'company' => __('The AI refused the company’s API key. An admin can change it under User management → Integrations.'),
            default => __('The AI assistant\'s API key was refused. Check ANTHROPIC_API_KEY on the server.'),
        };
    }
}
