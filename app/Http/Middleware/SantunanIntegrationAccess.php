<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class SantunanIntegrationAccess
{
    public function handle(Request $request, Closure $next)
    {
        $expected = config('santunan_integration.token');
        if (! is_string($expected) || strlen($expected) < 32) {
            return response()->json(['code' => 'INTEGRATION_NOT_CONFIGURED', 'message' => 'Integrasi belum dikonfigurasi.'], 503);
        }
        $provided = $request->bearerToken();
        if (! is_string($provided) || ! hash_equals($expected, $provided)) {
            return response()->json(['message' => 'Unauthorized.'], 401);
        }
        return $next($request)->header('Cache-Control', 'no-store, private');
    }
}
