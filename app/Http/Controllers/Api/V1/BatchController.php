<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BatchOpFailed;
use App\Http\Controllers\Controller;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;

/**
 * POST /batch: several changes saved together or not at all (the project manager's Save button).
 * Each op is an ordinary API call, run in turn through the usual routes, middleware and checks,
 * with the caller's login, inside one transaction on the customer's database. The first one that
 * fails undoes all of them; its own answer is returned, with X-Batch-Op naming which op it was.
 *
 * An op that makes something can be named (ref); a later op's body then uses its id by giving
 * "@ref:name" as a value (e.g. a field put inside one made earlier in the same batch).
 */
class BatchController extends Controller
{
    public const MAX_OPS = 200;

    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ops' => ['required', 'array', 'min:1', 'max:'.self::MAX_OPS],
            'ops.*.method' => ['required', 'string', 'in:POST,PUT,PATCH,DELETE'],
            // A path under /api, as the app's api() gives it: no other host, no way out, no batch in a batch.
            'ops.*.path' => ['required', 'string', 'max:500', 'regex:#^/(?!batch(?:[/?]|$))[A-Za-z0-9_\-/.?=&%]*$#', 'not_regex:#\.\.|//#'],
            'ops.*.body' => ['nullable', 'array'],
            'ops.*.ref' => ['nullable', 'string', 'max:100', 'distinct'],
        ]);

        $kernel = app(Kernel::class);
        $results = [];
        try {
            DB::transaction(function () use ($data, $request, $kernel, &$results) {
                /** @var array<string, mixed> $made ids of the named ops so far */
                $made = [];
                foreach ($data['ops'] as $i => $op) {
                    $op['body'] = $this->withRefs($op['body'] ?? null, $made, $i);
                    $response = $kernel->handle($this->subRequest($request, $op));
                    if (! $response->isSuccessful()) {
                        throw new BatchOpFailed($i, $response);
                    }
                    $content = $response->getContent();
                    $body = $content === '' || $content === false ? null : json_decode($content, true);
                    if (! empty($op['ref'])) {
                        $made[$op['ref']] = is_array($body) ? ($body['id'] ?? null) : null;
                    }
                    $results[] = ['status' => $response->getStatusCode(), 'body' => $body];
                }
            });
        } catch (BatchOpFailed $failed) {
            $body = json_decode((string) $failed->response->getContent(), true);

            return response()->json(is_array($body) ? $body : ['message' => __('The changes could not be saved.')], $failed->response->getStatusCode())
                ->header('X-Batch-Op', (string) $failed->op);
        } finally {
            // Back to the batch's own request for the rest of this one.
            app()->instance('request', $request);
            Facade::clearResolvedInstance('request');
        }

        return response()->json(['results' => $results]);
    }

    /**
     * The body with each "@ref:name" value turned into the id that op made.
     *
     * @param  array<string, mixed>  $made
     */
    private function withRefs(mixed $value, array $made, int $op): mixed
    {
        if (is_array($value)) {
            // Keys too: a map by id (e.g. a workflow layout's spots) can name a part made just before.
            $out = [];
            foreach ($value as $key => $item) {
                $out[is_string($key) && str_starts_with($key, '@ref:') ? $this->withRefs($key, $made, $op) : $key] = $this->withRefs($item, $made, $op);
            }

            return $out;
        }
        if (is_string($value) && str_starts_with($value, '@ref:')) {
            $name = substr($value, 5);
            if (! array_key_exists($name, $made)) {
                throw new BatchOpFailed($op, response()->json(['message' => __('The changes could not be saved.')], 422));
            }

            return $made[$name];
        }

        return $value;
    }

    /** @param  array{method: string, path: string, body?: array<mixed>|null}  $op */
    private function subRequest(Request $outer, array $op): Request
    {
        $json = json_encode($op['body'] ?? new \stdClass);
        $server = array_merge($outer->server->all(), [
            'CONTENT_TYPE' => 'application/json',
            'CONTENT_LENGTH' => (string) strlen((string) $json),
            'HTTP_ACCEPT' => 'application/json',
        ]);
        $sub = Request::create('/api'.$op['path'], $op['method'], [], $outer->cookies->all(), [], $server, $json);
        $sub->setUserResolver($outer->getUserResolver());

        return $sub;
    }
}
