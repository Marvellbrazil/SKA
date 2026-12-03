<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class LoginController extends Controller
{
    public function showLoginForm()
    {
        if (Auth::check()) {
            return redirect()->route('admin.dashboard');
        }

        return view('admin.auth.login');
    }

    public function login(Request $request)
    {
        $request->validate([
            'username' => 'required|string',
            'password' => 'required|string',
        ]);

        $throttleKey = $this->throttleKey($request);

        // 1. Cek apakah percobaan sudah mencapai batas (5x)
        if (RateLimiter::tooManyAttempts($throttleKey, 3)) {
            $seconds = RateLimiter::availableIn($throttleKey);

            ActivityLog::create([
                'user_id' => null,
                'action' => 'LOGIN_LOCKOUT',
                'model_type' => User::class,
                'model_id' => null,
                'description' => "Login locked out for username: {$request->input('username')} ({$seconds}s remaining)",
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return redirect()->back()
                ->withInput($request->only('username'))
                ->with('error', "Terlalu banyak percobaan login. Silakan coba lagi dalam {$seconds} detik.");
        }

        $credentials = $request->only('username', 'password');
        $user = User::where('username', $credentials['username'])->first();

        if ($user) {
            if (! $user->is_active) {
                // 2. Tambah hitungan gagal (berlaku 60 detik)
                RateLimiter::hit($throttleKey, 60);

                ActivityLog::create([
                    'user_id' => null,
                    'action' => 'LOGIN_FAILED',
                    'model_type' => User::class,
                    'model_id' => $user->id,
                    'description' => "Failed login attempt - account inactive for username: {$credentials['username']}",
                    'ip_address' => $request->ip(),
                    'user_agent' => $request->userAgent(),
                ]);

                return redirect()->back()
                    ->withInput($request->only('username'))
                    ->with('error', 'Akun Anda telah dinonaktifkan.');
            }

            if (Auth::attempt($credentials)) {
                // 3. Reset hitungan rate limit saat login berhasil
                RateLimiter::clear($throttleKey);
                $request->session()->regenerate();

                ActivityLog::create([
                    'user_id' => Auth::id(),
                    'action' => 'LOGIN',
                    'model_type' => User::class,
                    'model_id' => Auth::id(),
                    'description' => "User logged in: {$user->username}",
                    'ip_address' => $request->ip(),
                    'user_agent' => $request->userAgent(),
                ]);

                return redirect()->route('admin.dashboard');
            }
        }

        // 4. Tambah hitungan gagal jika username tidak ditemukan atau password salah
        RateLimiter::hit($throttleKey, 60);

        ActivityLog::create([
            'user_id' => null,
            'action' => 'LOGIN_FAILED',
            'model_type' => User::class,
            'model_id' => $user->id ?? null,
            'description' => "Failed login attempt for username: {$credentials['username']}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()
            ->withInput($request->only('username'))
            ->with('error', 'Username atau password salah.');
    }

    public function logout(Request $request)
    {
        // Log activity logout
        if (Auth::check()) {
            ActivityLog::create([
                'user_id' => Auth::id(),
                'action' => 'LOGOUT',
                'model_type' => User::class,
                'model_id' => Auth::id(),
                'description' => 'User logged out: '.Auth::user()->username,
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        }

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('admin.login');
    }

    protected function throttleKey(Request $request): string
    {
        return Str::transliterate(Str::lower($request->input('username')).'|'.$request->ip());
    }
}
