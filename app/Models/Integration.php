<?php

namespace App\Models;

use App\Support\Integrations\Integrations;
use App\Support\Integrations\Provider;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Throwable;

/**
 * One of a company's integrations (see App\Support\Integrations). secrets are encrypted at rest and
 * hidden from every API answer: the browser only learns which of them are filled in (secretsSet).
 */
class Integration extends Model
{
    protected $fillable = ['provider', 'name', 'is_active', 'settings', 'secrets', 'created_by'];

    protected $hidden = ['secrets'];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'settings' => 'array',
            'secrets' => 'encrypted:array',
            'last_used_at' => 'datetime',
            'last_error_at' => 'datetime',
        ];
    }

    public function provider(): ?Provider
    {
        return Integrations::provider($this->provider);
    }

    /** A setting, else its default. */
    public function setting(string $key, mixed $default = null): mixed
    {
        $value = $this->settings[$key] ?? null;

        return $value === null || $value === '' ? $default : $value;
    }

    public function secret(string $key): ?string
    {
        $value = $this->secrets[$key] ?? null;

        return $value === null || $value === '' ? null : (string) $value;
    }

    /** Which secrets are filled in, by key (their values never go to the browser). */
    public function secretsSet(): array
    {
        return collect($this->provider()?->secretKeys() ?? [])->mapWithKeys(fn (string $k) => [$k => $this->secret($k) !== null])->all();
    }

    /** Runs a call to the service, keeping how it went (last_used_at, or last_error). */
    public function track(callable $call): mixed
    {
        try {
            $result = $call();
            $this->forceFill(['last_used_at' => now(), 'last_error' => null, 'last_error_at' => null])->saveQuietly();

            return $result;
        } catch (Throwable $e) {
            $this->forceFill(['last_error' => Str::limit($e->getMessage(), 1000), 'last_error_at' => now()])->saveQuietly();
            throw $e;
        }
    }

    /** As the API shows it: no secrets, only whether each is filled in. */
    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'provider' => $this->provider,
            'name' => $this->name,
            'is_active' => $this->is_active,
            'settings' => (object) ($this->settings ?? []),
            'secrets_set' => (object) $this->secretsSet(),
            'last_used_at' => $this->last_used_at?->toIso8601String(),
            'last_error' => $this->last_error,
            'last_error_at' => $this->last_error_at?->toIso8601String(),
        ];
    }
}
