<?php

namespace App\Support;

use App\Models\ApiWebhook;
use App\Models\Meta;
use App\Models\MetaParam;
use App\Models\PersonalAccessToken;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * The OpenAPI 3.1 description of the integration API as one key sees it: its resources, each
 * with its fields from the meta's params, and the webhooks. Other apps (and tools that make
 * clients from OpenAPI) read it from GET /api/v1/openapi.json.
 */
class OpenApi
{
    /** Params that are no column of the record. */
    private const NOT_FIELDS = ['chart', 'widget', 'role', 'field', 'button', 'label'];

    /** @return array<string, mixed> */
    public static function document(PersonalAccessToken $token, ?User $user, string $serverUrl): array
    {
        $resources = ApiClients::resources($token, $user);
        $paths = [];
        $schemas = [
            'Error' => ['type' => 'object', 'properties' => ['message' => ['type' => 'string'], 'errors' => ['type' => 'object']]],
            'PageMeta' => ['type' => 'object', 'properties' => [
                'current_page' => ['type' => 'integer'], 'last_page' => ['type' => 'integer'],
                'per_page' => ['type' => 'integer'], 'total' => ['type' => 'integer'],
            ]],
            'Webhook' => self::webhookSchema(),
            'WebhookEvent' => ['type' => 'object', 'properties' => [
                'id' => ['type' => 'string', 'format' => 'uuid'],
                'event' => ['type' => 'string', 'enum' => [...ApiWebhook::EVENTS, 'ping']],
                'resource' => ['type' => 'string'],
                'record_id' => ['type' => 'integer'],
                'status_id' => ['type' => 'integer', 'description' => 'For record.status_changed: the status the record moved into.'],
                'occurred_at' => ['type' => 'string', 'format' => 'date-time'],
                'data' => ['type' => 'object', 'description' => 'The record as GET …/records/{id} returns it. Not sent for record.deleted.'],
            ]],
        ];

        foreach ($resources as $meta) {
            $name = ApiClients::resourceName($meta);
            $schema = self::schemaName($name);
            $schemas[$schema] = self::recordSchema($meta);
            $writable = ApiClients::canWrite($token, $meta->id);
            $paths["/resources/{$name}/records"] = array_filter([
                'get' => self::listOperation($meta, $name, $schema),
                'post' => $writable ? self::writeOperation($meta, $name, $schema, 'create') : null,
            ]);
            $paths["/resources/{$name}/records/{id}"] = array_filter([
                'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']]],
                'get' => [
                    'tags' => [$meta->name], 'summary' => "One record of {$meta->name}", 'operationId' => "get_{$name}",
                    'responses' => ['200' => self::json($schema), '404' => self::error('Not found')],
                ],
                'patch' => $writable ? self::writeOperation($meta, $name, $schema, 'update') : null,
                'delete' => $writable ? [
                    'tags' => [$meta->name], 'summary' => "Delete a record of {$meta->name}", 'operationId' => "delete_{$name}",
                    'responses' => ['204' => ['description' => 'Deleted'], '404' => self::error('Not found')],
                ] : null,
            ]);
        }

        return [
            'openapi' => '3.1.0',
            'info' => [
                'title' => config('app.name').' API',
                'version' => '1.0.0',
                'description' => 'Read and change records through the grids and forms this API key may use. '
                    .'Send the key as a bearer token. Each key may make '.config('api.rate_limit').' requests a minute; '
                    .'X-RateLimit-Remaining says how many are left. Webhook deliveries are signed: '
                    .'X-Webhook-Signature is "t={unix time},v1={hex HMAC-SHA256 of "{t}.{body}" with the webhook secret}".',
            ],
            'servers' => [['url' => $serverUrl]],
            'security' => [['apiKey' => []]],
            'paths' => [
                '/resources' => ['get' => [
                    'tags' => ['Resources'], 'summary' => 'The resources this key may use', 'operationId' => 'list_resources',
                    'responses' => ['200' => ['description' => 'OK']],
                ]],
                '/resources/{resource}' => ['get' => [
                    'tags' => ['Resources'], 'summary' => 'One resource and its fields', 'operationId' => 'get_resource',
                    'parameters' => [['name' => 'resource', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string', 'enum' => $resources->map(fn (Meta $m) => ApiClients::resourceName($m))->values()->all()]]],
                    'responses' => ['200' => ['description' => 'OK'], '404' => self::error('Not found')],
                ]],
                ...$paths,
                '/webhooks' => [
                    'get' => ['tags' => ['Webhooks'], 'summary' => "This key's webhooks", 'operationId' => 'list_webhooks', 'responses' => ['200' => ['description' => 'OK']]],
                    'post' => ['tags' => ['Webhooks'], 'summary' => 'Subscribe to record changes', 'operationId' => 'create_webhook',
                        'description' => 'The answer holds the secret that signs deliveries, once. A ping event is sent right away.',
                        'requestBody' => self::body(['$ref' => '#/components/schemas/Webhook'], true),
                        'responses' => ['201' => ['description' => 'Created'], '422' => self::error('Invalid')]],
                ],
                '/webhooks/{id}' => [
                    'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]],
                    'patch' => ['tags' => ['Webhooks'], 'summary' => 'Change a webhook', 'operationId' => 'update_webhook',
                        'requestBody' => self::body(['$ref' => '#/components/schemas/Webhook'], true),
                        'responses' => ['200' => ['description' => 'OK'], '422' => self::error('Invalid')]],
                    'delete' => ['tags' => ['Webhooks'], 'summary' => 'Remove a webhook', 'operationId' => 'delete_webhook', 'responses' => ['204' => ['description' => 'Removed']]],
                ],
                '/webhooks/{id}/ping' => ['post' => [
                    'tags' => ['Webhooks'], 'summary' => 'Send a test event', 'operationId' => 'ping_webhook',
                    'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]],
                    'responses' => ['202' => ['description' => 'Queued']],
                ]],
            ],
            'webhooks' => collect(ApiWebhook::EVENTS)->mapWithKeys(fn (string $event) => [$event => ['post' => [
                'summary' => "Sent when a record is {$event}",
                'requestBody' => self::body(['$ref' => '#/components/schemas/WebhookEvent'], true),
                'responses' => ['200' => ['description' => 'Any 2xx answer counts as delivered']],
            ]]])->all(),
            'components' => [
                'securitySchemes' => ['apiKey' => ['type' => 'http', 'scheme' => 'bearer', 'description' => 'An API key made by an administrator.']],
                'schemas' => $schemas,
            ],
        ];
    }

    /**
     * The fields of a resource's records, from its meta's params.
     *
     * @return list<array<string, mixed>>
     */
    public static function fields(Meta $meta): array
    {
        return self::fieldParams($meta)->map(fn (MetaParam $p) => array_filter([
            'name' => $p->field_path,
            'label' => $p->label_name ?: $p->param_name,
            'type' => $p->data_type,
            'required' => (bool) $p->is_required,
            'primary_key' => (bool) $p->is_primary,
            'unique' => (bool) $p->is_unique,
            'filterable' => (bool) $p->is_criteria,
            'references' => $p->is_select && $p->ref_meta_id ? Meta::whereKey($p->ref_meta_id)->value('code') : null,
        ], fn ($value) => $value !== null && $value !== false))->values()->all();
    }

    /** @return Collection<int, MetaParam> */
    private static function fieldParams(Meta $meta): Collection
    {
        return GridReuse::params($meta)
            ->reject(fn (MetaParam $p) => in_array($p->data_type, self::NOT_FIELDS, true) || ! preg_match('/^[A-Za-z_]\w*$/', (string) $p->field_path))
            ->values();
    }

    /** @return array<string, mixed> */
    private static function recordSchema(Meta $meta): array
    {
        $properties = [];
        foreach (self::fieldParams($meta) as $p) {
            $properties[$p->field_path] = array_filter([
                ...self::type($p),
                'title' => $p->label_name ?: $p->param_name,
                'readOnly' => $p->is_primary ? true : null,
            ], fn ($value) => $value !== null);
        }

        return ['type' => 'object', 'properties' => $properties ?: (object) [], 'additionalProperties' => true];
    }

    /** @return array<string, mixed> */
    private static function type(MetaParam $param): array
    {
        return match ($param->data_type) {
            'integer' => ['type' => ['integer', 'null']],
            'decimal' => ['type' => ['number', 'null']],
            'boolean' => ['type' => ['boolean', 'integer', 'null']],
            'date' => ['type' => ['string', 'null'], 'format' => 'date'],
            'datetime' => ['type' => ['string', 'null'], 'format' => 'date-time'],
            'detail', 'subgrid' => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => 'Lines. Sending them replaces all of the record\'s lines.'],
            'singlefile', 'multifile' => ['description' => 'Files: read only through this API.', 'readOnly' => true],
            default => ['type' => ['string', 'null']],
        };
    }

    /** @return array<string, mixed> */
    private static function listOperation(Meta $meta, string $name, string $schema): array
    {
        $filters = self::fieldParams($meta)->where('is_criteria', true)->map(fn (MetaParam $p) => [
            'name' => "filter[{$p->field_path}]", 'in' => 'query', 'schema' => ['type' => 'string'],
            'description' => $p->is_mandatory_criteria ? 'Required: no records come back until it is set.' : null,
        ])->map(fn (array $param) => array_filter($param))->values()->all();

        return [
            'tags' => [$meta->name], 'summary' => "List {$meta->name}", 'operationId' => "list_{$name}",
            'parameters' => [
                ['name' => 'page', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 1]],
                ['name' => 'per_page', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 1, 'maximum' => (int) config('api.max_per_page')]],
                ['name' => 'search', 'in' => 'query', 'schema' => ['type' => 'string']],
                ['name' => 'sort', 'in' => 'query', 'schema' => ['type' => 'string']],
                ['name' => 'dir', 'in' => 'query', 'schema' => ['type' => 'string', 'enum' => ['asc', 'desc']]],
                ...$filters,
            ],
            'responses' => [
                '200' => ['description' => 'OK', 'content' => ['application/json' => ['schema' => ['type' => 'object', 'properties' => [
                    'data' => ['type' => 'array', 'items' => ['$ref' => "#/components/schemas/{$schema}"]],
                    'meta' => ['$ref' => '#/components/schemas/PageMeta'],
                ]]]]],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function writeOperation(Meta $meta, string $name, string $schema, string $kind): array
    {
        return array_filter([
            'tags' => [$meta->name],
            'summary' => ($kind === 'create' ? 'Add a record to ' : 'Change a record of ').$meta->name,
            'operationId' => "{$kind}_{$name}",
            'description' => $kind === 'update' ? 'Only the fields sent change.' : null,
            'requestBody' => self::body(['$ref' => "#/components/schemas/{$schema}"], true),
            'responses' => [
                ($kind === 'create' ? '201' : '200') => self::json($schema),
                '422' => self::error('The values were refused'),
            ],
        ], fn ($value) => $value !== null);
    }

    /** @return array<string, mixed> */
    private static function webhookSchema(): array
    {
        return ['type' => 'object', 'required' => ['url', 'events', 'resources'], 'properties' => [
            'url' => ['type' => 'string', 'format' => 'uri', 'description' => 'https, on the public internet'],
            'events' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ApiWebhook::EVENTS]],
            'resources' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Resource names this key may read'],
            'is_active' => ['type' => 'boolean'],
        ]];
    }

    /** @return array<string, mixed> */
    private static function json(string $schema): array
    {
        return ['description' => 'OK', 'content' => ['application/json' => ['schema' => ['$ref' => "#/components/schemas/{$schema}"]]]];
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private static function body(array $schema, bool $required): array
    {
        return ['required' => $required, 'content' => ['application/json' => ['schema' => $schema]]];
    }

    /** @return array<string, mixed> */
    private static function error(string $description): array
    {
        return ['description' => $description, 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Error']]]];
    }

    private static function schemaName(string $resource): string
    {
        return str_replace(' ', '', ucwords(str_replace(['-', '_', '.'], ' ', $resource)));
    }
}
