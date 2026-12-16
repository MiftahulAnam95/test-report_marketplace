<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Header keamanan dasar untuk semua respons web.
 * Semua aset (Bootstrap, Chart.js, SweetAlert2, Select2, jQuery, font) disajikan
 * dari domain sendiri sehingga CSP cukup 'self'.
 */
final class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        $response->headers->set('Referrer-Policy', 'same-origin');
        $response->headers->set('Permissions-Policy', 'geolocation=(), microphone=(), camera=()');
        $response->headers->set(
            'Content-Security-Policy',
            "default-src 'self'; "
            ."style-src 'self' 'unsafe-inline'; "
            ."script-src 'self'; "
            ."img-src 'self' data:; "
            ."font-src 'self'; "
            ."connect-src 'self'; "
            ."base-uri 'none'; "
            ."form-action 'self'; "
            ."frame-ancestors 'self'",
        );

        return $response;
    }
}
