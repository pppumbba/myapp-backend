<?php

namespace App\Http\Middleware;

use App\Support\ApiClients;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * API keys (ApiClients) work on the integration API (/api/v1, routes named "v1.") only, never on
 * the app's own routes, where their scopes would not apply. Runs on every api route.
 */
class KeepApiClientsOut
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->routeIs('v1.*') && $request->bearerToken() !== null
            && ApiClients::isClient($request->user('sanctum')?->currentAccessToken())) {
            return response()->json(['message' => __('API keys only work on /api/v1.')], 403);
        }

        return $next($request);
    }
}
