<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Header keamanan dasar untuk semua respons web.
 *
 * CSP membatasi sumber style/script ke aset lokal aplikasi dan CDN Bootstrap
 * yang dipakai dashboard, serta memblokir framing.
 */
final class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Permissions-Policy', 'geolocation=(), microphone=(), camera=()');
        $response->headers->set(
            'Content-Security-Policy',
            "default-src 'self'; "
            ."style-src 'self' https://cdn.jsdelivr.net; "
            ."script-src 'self'; "
            ."img-src 'self' data:; "
            ."font-src 'self'; "
            ."connect-src 'self'; "
            ."base-uri 'none'; "
            ."form-action 'self'; "
            ."frame-ancestors 'none'",
        );

        return $response;
    }
}
