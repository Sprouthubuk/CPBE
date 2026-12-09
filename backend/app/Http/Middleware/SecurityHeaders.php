<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Headers for everything Laravel answers (the admin, the API, Verity's pages), so they don't depend on the
 * server's nginx config. The Astro site sets its own (frontend/src/middleware.ts). SAMEORIGIN, not DENY: the
 * admin's Games page shows a game preview in a frame from the same site.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $h = $response->headers;
        $h->set('X-Frame-Options', 'SAMEORIGIN', false);
        $h->set('X-Content-Type-Options', 'nosniff', false);
        $h->set('Referrer-Policy', 'strict-origin-when-cross-origin', false);
        if (app()->environment('production') && $request->isSecure()) {
            $h->set('Strict-Transport-Security', 'max-age=31536000', false);
        }

        return $response;
    }
}
