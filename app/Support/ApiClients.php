<?php

namespace App\Support;

use App\Models\Customer;
use App\Models\Meta;
use App\Models\PersonalAccessToken;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Laravel\Sanctum\Contracts\HasAbilities;

/**
 * API keys: login tokens another app uses for the integration API (/api/v1). A key is a
 * personal_access_tokens row with the "client" ability, made by an administrator, bound to the
 * customer they made it in, and acting as them, so every permission check still applies. Its
 * scopes narrow that further: "read:{meta id}" lists and reads records through that grid or form,
 * "write:{meta id}" adds, changes and deletes them. A key works only on /api/v1 (KeepApiClientsOut),
 * and a login token never works there (RequireApiClient).
 */
class ApiClients
{
    /** The ability that marks a token as an API key. */
    public const ABILITY = 'client';

    /** Meta types whose records a key may reach. */
    public const RESOURCE_TYPES = ['datagrid', 'form'];

    /** Whether this token is an API key. Login tokens have "*", which can() would match too. */
    public static function isClient(?HasAbilities $token): bool
    {
        return $token instanceof PersonalAccessToken && in_array(self::ABILITY, (array) $token->abilities, true);
    }

    /**
     * A new key for $user in $customer. The plain text is shown once; only its hash is kept.
     *
     * @param  list<array{meta_id: int, read?: bool, write?: bool}>  $scopes
     * @return array{token: PersonalAccessToken, plain_text: string}
     */
    public static function create(User $user, Customer $customer, string $name, array $scopes): array
    {
        $new = $user->createToken($name, self::abilities($scopes));
        $new->accessToken->forceFill(['customer_id' => $customer->id])->save();

        return ['token' => $new->accessToken, 'plain_text' => $new->plainTextToken];
    }

    /**
     * The abilities a key with these scopes has. Writing needs reading: an app that changes a
     * record gets it back in the answer.
     *
     * @param  list<array{meta_id: int, read?: bool, write?: bool}>  $scopes
     * @return list<string>
     */
    public static function abilities(array $scopes): array
    {
        $abilities = [self::ABILITY];
        foreach ($scopes as $scope) {
            $id = (int) $scope['meta_id'];
            if (! empty($scope['read']) || ! empty($scope['write'])) {
                $abilities[] = "read:{$id}";
            }
            if (! empty($scope['write'])) {
                $abilities[] = "write:{$id}";
            }
        }

        return array_values(array_unique($abilities));
    }

    /**
     * A key's scopes, one per meta.
     *
     * @return list<array{meta_id: int, read: bool, write: bool}>
     */
    public static function scopes(PersonalAccessToken $token): array
    {
        $scopes = [];
        foreach ((array) $token->abilities as $ability) {
            if (preg_match('/^(read|write):(\d+)$/', (string) $ability, $m)) {
                $scopes[(int) $m[2]] ??= ['meta_id' => (int) $m[2], 'read' => false, 'write' => false];
                $scopes[(int) $m[2]][$m[1]] = true;
            }
        }
        ksort($scopes);

        return array_values($scopes);
    }

    /** Whether the key may read records through this meta. */
    public static function canRead(PersonalAccessToken $token, int $metaId): bool
    {
        return self::isClient($token) && in_array("read:{$metaId}", (array) $token->abilities, true);
    }

    /** Whether the key may add, change and delete records through this meta. */
    public static function canWrite(PersonalAccessToken $token, int $metaId): bool
    {
        return self::isClient($token) && in_array("write:{$metaId}", (array) $token->abilities, true);
    }

    /**
     * The grids and forms this key may read, as the key's user may still view them.
     *
     * @return Collection<int, Meta>
     */
    public static function resources(PersonalAccessToken $token, ?User $user): Collection
    {
        $ids = array_column(self::scopes($token), 'meta_id');

        return Meta::with('type')->whereIn('id', $ids)
            ->whereHas('type', fn ($q) => $q->whereIn('code', self::RESOURCE_TYPES))
            ->orderBy('code')->get()
            ->filter(fn (Meta $meta) => Access::canReadRecords($user, $meta))
            ->values();
    }

    /** The resource name an app uses in addresses: the meta's code. */
    public static function resourceName(Meta $meta): string
    {
        return (string) $meta->code;
    }

    /** The key's name as people read it, without the plain text. */
    public static function label(PersonalAccessToken $token): string
    {
        return Str::limit((string) $token->name, 100);
    }

    /**
     * How a key shows in lists: never its secret.
     *
     * @return array<string, mixed>
     */
    public static function present(PersonalAccessToken $token): array
    {
        return [
            'id' => $token->id,
            'name' => self::label($token),
            'scopes' => self::scopes($token),
            'user_id' => (int) $token->tokenable_id,
            'last_used_at' => $token->last_used_at?->toIso8601String(),
            'created_at' => $token->created_at?->toIso8601String(),
        ];
    }
}
