<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use App\Services\EmailService;
use App\Services\PasswordResetService;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\View\View;

class PasswordResetLinkController extends Controller
{
    /**
     * Display the password reset link request view.
     */
    public function create(): View
    {
        return view('auth.forgot-password');
    }

    /**
     * Handle an incoming password reset link request.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function store(Request $request, PasswordResetService $resets, EmailService $mailer): RedirectResponse
    {
        $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
        ]);

        $email = Str::lower($request->input('email'));
        $status = RateLimiter::attempt(
            'forgot-password:'.hash('sha256', $email),
            3,
            fn () => $resets->send($email, $mailer),
            900,
        );

        if ($status === Password::RESET_LINK_SENT) {
            return back()->with('status', 'Periksa kotak masuk atau folder Spam/Junk. Tautan berlaku 30 menit dan hanya bisa dipakai sekali.');
        }

        $message = match ($status) {
            Password::INVALID_USER => 'Email ini tidak terdaftar di sistem ini. Periksa kembali alamat yang Anda masukkan.',
            Password::RESET_THROTTLED, false => 'Permintaan dibatasi sementara. Periksa email terakhir atau coba lagi dalam beberapa menit.',
            default => 'Email belum berhasil dikirim. Silakan coba lagi beberapa saat lagi.',
        };

        return back()->withInput(['email' => $email])->withErrors(['email' => $message]);
    }
}
