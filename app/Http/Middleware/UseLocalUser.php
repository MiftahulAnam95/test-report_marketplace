<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Login dinonaktifkan sementara sampai SSO terpasang
 * (config marketplace.auth.mode = 'none').
 *
 * Bila belum ada pengguna terautentikasi, request memakai pengguna lokal
 * sementara ber-role Super Admin yang TIDAK disimpan ke database. Dengan
 * begitu tampilan (auth()->user()->canManage()), ActivityLogger, ImportService,
 * dan middleware role tetap berjalan tanpa langkah login.
 *
 * Saat mode bukan 'none' (SSO aktif), middleware ini tidak melakukan apa-apa
 * sehingga pengguna harus datang dari guard autentikasi (SSO).
 */
class UseLocalUser
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('marketplace.auth.mode', 'none') === 'none' && ! Auth::check()) {
            Auth::setUser(self::localUser());
        }

        return $next($request);
    }

    /**
     * Pengguna lokal sementara (objek unsaved: id null, tidak bisa disimpan,
     * sehingga jejak audit tercatat dengan user_id null atas nama pengguna ini).
     */
    public static function localUser(): User
    {
        $user = new User();
        $user->forceFill([
            'name' => (string) config('marketplace.auth.local_user_name', 'Miftahul Anam'),
            'email' => (string) config('marketplace.auth.local_user_email', 'tanpa-login@localhost'),
            'role' => User::ROLE_SUPER_ADMIN,
            'is_active' => true,
        ]);

        return $user;
    }
}
