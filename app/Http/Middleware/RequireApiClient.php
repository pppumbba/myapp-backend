<?php

namespace App\Http\Middleware;

use App\Support\ApiClients;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The integration API (/api/v1) takes API keys only (ApiClients): a login token from the app
 * would carry its person's whole access, with no scopes to narrow it.
 */
class RequireApiClient
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! ApiClients::isClient($request->user('sanctum')?->currentAccessToken())) {
            return response()->json(['message' => __('Use an API key for this API.')], 403);
        }

        return $next($request);
    }
}
