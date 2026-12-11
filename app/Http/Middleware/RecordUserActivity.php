<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RecordUserActivity
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $user = $request->user();
        $now = now();
        $cutoff = $now->copy()->subMinute();

        if ($response->isSuccessful() && $user && $request->session()->exists('session_version')
            && (! $user->last_activity_at || $user->last_activity_at->lessThanOrEqualTo($cutoff))) {
            User::whereKey($user->id)
                ->where(fn ($query) => $query->whereNull('last_activity_at')->orWhere('last_activity_at', '<=', $cutoff))
                ->toBase()->update(['last_activity_at' => $now]);
        }

        return $response;
    }
}
