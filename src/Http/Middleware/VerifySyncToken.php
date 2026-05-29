<?php

namespace MarceliTo\LaravelSync\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifySyncToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = config('laravel-sync.token');

        if (empty($token)) {
            abort(403, 'Sync token not configured.');
        }

        if (! hash_equals($token, (string) $request->bearerToken())) {
            abort(403, 'Invalid sync token.');
        }

        // IP whitelist check
        $allowedIps = config('laravel-sync.allowed_ips', []);

        if (! empty($allowedIps) && ! in_array($request->ip(), $allowedIps)) {
            abort(403, 'IP not allowed.');
        }

        return $next($request);
    }
}
