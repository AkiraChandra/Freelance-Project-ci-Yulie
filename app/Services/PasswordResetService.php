<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class PasswordResetService
{
    public const EXPIRY_MINUTES = 30;

    public function send(string $email, EmailService $mailer): void
    {
        $user = User::where('email', $email)->first();
        if (! $user) {
            return;
        }

        $baseUrl = rtrim(config('app.url'), '/');
        if (! str_starts_with($baseUrl, 'https://')) {
            logger()->warning('Password reset requires an HTTPS application URL.');
            return;
        }

        $token = bin2hex(random_bytes(32));
        $issued = DB::transaction(function () use ($user, $token) {
            $currentUser = User::whereKey($user->getKey())->lockForUpdate()->first();
            if (! $currentUser || $currentUser->email !== $user->email) {
                return false;
            }

            $tokens = DB::table('password_reset_tokens')->where('email', $user->email);
            if ((clone $tokens)->where('created_at', '>', now()->subMinute())->exists()) {
                return false;
            }

            DB::table('password_reset_tokens')->updateOrInsert(['email' => $user->email], [
                'token' => hash('sha256', $token),
                'created_at' => now(),
            ]);

            return true;
        });

        if ($issued) {
            $url = $baseUrl.route('password.reset', ['token' => $token, 'email' => $user->email], false);
            $mailer->send(
                $user->email,
                'Atur ulang password Yulie',
                view('emails.password-reset', ['url' => $url])->render(),
                "Atur ulang password Yulie dalam 30 menit:\n$url\n\nJika Anda tidak meminta reset, abaikan email ini.",
                'password-reset/'.hash('sha256', $token),
            );
        }
    }

    public function isValid(string $email, string $token): bool
    {
        return $this->validToken($email, $token)->exists();
    }

    public function reset(string $email, string $token, string $password): ?User
    {
        return DB::transaction(function () use ($email, $token, $password) {
            $user = User::where('email', $email)->lockForUpdate()->first();
            if (! $user || $this->validToken($user->email, $token)->delete() !== 1) {
                return null;
            }

            $user->forceFill([
                'password' => Hash::make($password),
                'remember_token' => Str::random(60),
                'session_version' => Str::random(32),
            ])->save();
            $user->tokens()->delete();

            return $user;
        });
    }

    private function validToken(string $email, string $token): \Illuminate\Database\Query\Builder
    {
        return DB::table('password_reset_tokens')
            ->where('email', $email)
            ->where('token', hash('sha256', $token))
            ->where('created_at', '>', now()->subMinutes(self::EXPIRY_MINUTES));
    }
}
