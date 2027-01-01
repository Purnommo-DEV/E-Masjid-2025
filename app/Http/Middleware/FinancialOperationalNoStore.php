<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

final class FinancialOperationalNoStore
{
    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);
        if ($request->routeIs('financial-v2.*', 'internal.ziswaf.*', 'public.ziswaf.*')) {
            $response->headers->set('Cache-Control', 'private, no-store, max-age=0');
            $response->headers->set('Pragma', 'no-cache');
        }

        return $response;
    }
}
