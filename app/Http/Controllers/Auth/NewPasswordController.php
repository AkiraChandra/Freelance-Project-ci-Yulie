<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\PasswordResetService;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules;

class NewPasswordController extends Controller
{
    private const INVALID_LINK = 'Tautan ini sudah kedaluwarsa, sudah digunakan, atau tidak valid. Minta tautan baru untuk melanjutkan.';

    /**
     * Display the password reset view.
     */
    public function create(Request $request, PasswordResetService $resets): Response|RedirectResponse
    {
        $email = $request->query('email');
        if (! is_string($email) || ! $resets->isValid(Str::lower($email), $request->route('token'))) {
            return redirect()->route('password.request')
                ->withErrors(['reset_link' => self::INVALID_LINK])
                ->header('Referrer-Policy', 'no-referrer')
                ->header('Cache-Control', 'no-store, private');
        }

        return response()->view('auth.reset-password', ['request' => $request])
            ->header('Referrer-Policy', 'no-referrer')
            ->header('Cache-Control', 'no-store, private');
    }

    /**
     * Handle an incoming new password request.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function store(Request $request, PasswordResetService $resets): RedirectResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'size:64'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
        ]);

        $user = $resets->reset(Str::lower($data['email']), $data['token'], $data['password']);
        if (! $user) {
            return redirect()->route('password.request')->withErrors(['reset_link' => self::INVALID_LINK]);
        }

        event(new PasswordReset($user));

        return redirect()->route('login')->with('status', 'Kata sandi berhasil diperbarui. Silakan masuk dengan kata sandi baru Anda.');
    }
}
