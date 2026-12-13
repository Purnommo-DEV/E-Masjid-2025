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
        $custom = $request->header('X-Santunan-Integration-Token');
        $hasCustom = $request->headers->has('X-Santunan-Integration-Token');
        $hasAuthorization = $request->headers->has('Authorization');
        $configured = is_string($expected) && strlen($expected) >= 32;
        $bearerMatches = $configured && is_string($provided) && hash_equals($expected, $provided);
        $customMatches = $configured && is_string($custom) && hash_equals($expected, $custom);
        // When both transports are present, neither may override an invalid credential.
        $matches = ($hasCustom || $hasAuthorization)
            && (! $hasCustom || $customMatches)
            && (! $hasAuthorization || $bearerMatches);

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
                    'custom_header_present' => $hasCustom,
                    'hash_equals_result' => $matches,
                    'config_cached' => app()->configurationIsCached(),
                    'config_cache_custom_path' => app()->getCachedConfigPath() !== app()->bootstrapPath('cache/config.php'),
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
