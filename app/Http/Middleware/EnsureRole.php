<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pembatasan akses berbasis role: route:middleware('role:super_admin,admin_operational').
 * Super Admin selalu boleh; role lain hanya pada route yang menyebut role-nya.
 */
class EnsureRole
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();
        if ($user === null) {
            return $request->expectsJson()
                ? response()->json(['message' => 'Belum login.'], 401)
                : redirect()->guest(route('login'));
        }
        if (! $user->is_active) {
            auth()->logout();
            return $request->expectsJson()
                ? response()->json(['message' => 'Akun nonaktif.'], 403)
                : redirect()->route('login')->withErrors(['email' => 'Akun Anda nonaktif. Hubungi administrator.']);
        }
        if ($roles !== [] && ! $user->hasRole(...$roles) && ! $user->isSuperAdmin()) {
            abort(403, 'Anda tidak memiliki izin untuk membuka halaman ini.');
        }

        return $next($request);
    }
}
