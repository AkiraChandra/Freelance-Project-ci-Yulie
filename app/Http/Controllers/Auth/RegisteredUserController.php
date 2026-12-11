<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\EmailService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Spatie\Permission\Models\Role;

class RegisteredUserController extends Controller
{
    /**
     * Display the registration view.
     */
    public function create(): View
    {
        return view('auth.register');
    }

    /**
     * Handle an incoming registration request.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function store(Request $request, EmailService $mailer): RedirectResponse
    {
        $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:'.User::class],
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
        ]);

        $user = DB::transaction(function () use ($request) {
            $role = Role::findByName('staff', 'web');
            $user = new User($request->only('name', 'email', 'password'));
            $user->forceFill(['self_registered' => true, 'status' => 'pending', 'role_id' => $role->id])->save();
            $user->assignRole($role);

            return $user;
        });

        return redirect()->route('login')->with('status', $this->sendVerification($user, $mailer)
            ? 'Akun berhasil dibuat. Periksa email untuk verifikasi.'
            : 'Akun berhasil dibuat, tetapi email belum terkirim. Gunakan Kirim ulang email verifikasi.');
    }

    public function verify(User $user, string $hash): RedirectResponse
    {
        abort_unless($user->self_registered && hash_equals(hash('sha256', $user->email), $hash), 403);
        if (! $user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
        }

        return redirect()->route('login')->with('status', $user->approved_at
            ? 'Email Anda sudah diverifikasi.'
            : 'Email berhasil diverifikasi. Akun Anda menunggu persetujuan Owner.');
    }

    public function resend(Request $request, EmailService $mailer): RedirectResponse
    {
        $data = $request->validate(['verification_email' => ['required', 'email', 'max:255']]);
        $email = Str::lower($data['verification_email']);
        $user = User::whereEmail($email)->first();
        if (! $user) {
            throw ValidationException::withMessages(['verification_email' => 'Alamat email ini belum terdaftar.']);
        }

        if (! $user->self_registered || $user->hasVerifiedEmail()) {
            throw ValidationException::withMessages(['verification_email' => 'Akun ini tidak memerlukan verifikasi email pendaftaran.']);
        }

        $sent = RateLimiter::attempt('registration-verification:'.hash('sha256', $email), 3,
            fn () => $this->sendVerification($user, $mailer), 900);
        if (! $sent) {
            throw ValidationException::withMessages(['verification_email' => 'Email verifikasi belum terkirim. Silakan coba lagi nanti.']);
        }

        return redirect()->route('registration.resend.form')
            ->with('status', 'Email verifikasi telah dikirim. Periksa kotak masuk atau folder Spam.');
    }

    private function sendVerification(User $user, EmailService $mailer): bool
    {
        $path = URL::temporarySignedRoute('registration.verify', now()->addMinutes(60), [
            'user' => $user->id,
            'hash' => hash('sha256', $user->email),
        ], absolute: false);
        $url = rtrim(config('app.url'), '/').$path;

        return $mailer->send(
            $user->email,
            'Yulie — Verifikasi email Anda',
            '<p>Verifikasi alamat email untuk melanjutkan pendaftaran akun Yulie.</p><p><a href="'.e($url).'">Verifikasi email</a></p><p>Tautan berlaku 60 menit.</p>',
            "Verifikasi alamat email akun Yulie Anda:\n$url\n\nTautan berlaku 60 menit.",
            'registration-verification/'.hash('sha256', $url),
        );
    }
}
