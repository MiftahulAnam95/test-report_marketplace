<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pembatasan akses berbasis role: route:middleware('role:super_admin,admin_operational').
 * Super Admin selalu boleh; role lain hanya pada route yang menyebut role-nya.
 *
 * Login dinonaktifkan sementara (mode 'none'): pengguna datang dari middleware
 * UseLocalUser (Super Admin lokal). Saat SSO aktif (mode 'sso'), pengguna yang
 * tidak terautentikasi ditolak dengan 401 (JSON) / 403 (halaman).
 */
class EnsureRole
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();
        if ($user === null) {
            return $request->expectsJson()
                ? response()->json(['message' => 'Belum terautentikasi.'], 401)
                : abort(403, 'Anda belum terautentikasi. Silakan masuk melalui SSO.');
        }

        if (! $user->is_active) {
            // Pengguna lokal sementara tidak punya id & tidak disimpan; jangan logout.
            if ($user->exists) {
                auth()->logout();
            }
            abort(403, 'Akun Anda nonaktif. Hubungi administrator.');
        }

        if ($roles !== [] && ! $user->hasRole(...$roles) && ! $user->isSuperAdmin()) {
            abort(403, 'Anda tidak memiliki izin untuk membuka halaman ini.');
        }

        return $next($request);
    }
}
