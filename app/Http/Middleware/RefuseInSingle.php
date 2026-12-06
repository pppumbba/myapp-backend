<?php

namespace App\Http\Middleware;

use App\Support\Customers;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Routes of the many-customer edition only (signing up, making and joining customers, invite
 * codes): in the single edition (APP_SINGLE) administrators add everyone, so these are refused.
 */
class RefuseInSingle
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_if(Customers::single(), 403, __('Accounts are added by an administrator.'));

        return $next($request);
    }
}
