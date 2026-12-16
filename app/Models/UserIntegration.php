<?php

namespace App\Models;

use App\Models\Concerns\OnMainSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A person's own connection to an outside service (see the user_integrations migration). */
class UserIntegration extends Model
{
    use OnMainSchema;

    protected $fillable = ['user_id', 'provider', 'settings', 'secrets'];

    protected $hidden = ['secrets'];

    protected function casts(): array
    {
        return [
            'settings' => 'array',
            'secrets' => 'encrypted:array',
            'last_used_at' => 'datetime',
            'last_error_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function secret(string $key): ?string
    {
        $value = $this->secrets[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /** Keeps how its last use went; the error is the service's own words, never the key. */
    public function used(?string $error = null): void
    {
        $this->forceFill($error === null
            ? ['last_used_at' => now(), 'last_error' => null, 'last_error_at' => null]
            : ['last_error' => mb_substr($error, 0, 1000), 'last_error_at' => now()])->saveQuietly();
    }
}
