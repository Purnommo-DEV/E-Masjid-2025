<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class SantunanIntegrationAccess
{
    public function handle(Request $request, Closure $next)
    {
        $expected = config('santunan_integration.token');
        $provided = $request->bearerToken();
        $configured = is_string($expected) && strlen($expected) >= 32;
        $matches = $configured && is_string($provided) && hash_equals($expected, $provided);

        if (config('santunan_integration.diagnostics') === true) {
            try {
                // Explicit allowlist: never attach the request, headers, tokens or exceptions.
                // Use the existing private file channel, not a stack that may forward externally.
                \Illuminate\Support\Facades\Log::channel('single')->info('santunan_integration_auth_diagnostic', [
                    'correlation_id' => (string) \Illuminate\Support\Str::uuid(),
                    'configured_token_present' => is_string($expected) && $expected !== '',
                    'configured_token_length' => is_string($expected) ? strlen($expected) : 0,
                    'authorization_header_present' => $request->headers->has('Authorization'),
                    'http_authorization_present' => $request->server->has('HTTP_AUTHORIZATION'),
                    'redirect_http_authorization_present' => $request->server->has('REDIRECT_HTTP_AUTHORIZATION'),
                    'bearer_token_present' => is_string($provided) && $provided !== '',
                    'bearer_token_length' => is_string($provided) ? strlen($provided) : 0,
                    'hash_equals_result' => $matches,
                    'config_cached' => app()->configurationIsCached(),
                ]);
            } catch (\Throwable) {
                // Diagnostic failure must not change authentication or expose logging errors.
            }
        }

        if (! $configured) {
            return response()->json(['code' => 'INTEGRATION_NOT_CONFIGURED', 'message' => 'Integrasi belum dikonfigurasi.'], 503);
        }
        if (! $matches) {
            return response()->json(['message' => 'Unauthorized.'], 401);
        }
        return $next($request)->header('Cache-Control', 'no-store, private');
    }
}
