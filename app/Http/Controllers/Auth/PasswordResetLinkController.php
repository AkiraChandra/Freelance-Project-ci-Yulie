<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use App\Services\EmailService;
use App\Services\PasswordResetService;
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
        RateLimiter::attempt('forgot-password:'.hash('sha256', $email), 3, function () use ($email, $resets, $mailer) {
            app()->terminating(function () use ($email, $resets, $mailer) {
                static $sent = false;
                if (! $sent) {
                    $sent = true;
                    $resets->send($email, $mailer);
                }
            });
        }, 900);

        return back()->with('status', 'Jika email terdaftar, tautan reset password akan dikirim.');
    }
}
