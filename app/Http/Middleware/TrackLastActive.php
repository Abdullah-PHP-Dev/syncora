<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Records when a signed-in person was last active (users.last_active_at), at most once per
 * interval, for "active within / inactive for N days" audiences. Never blocks the request.
 */
class TrackLastActive
{
    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);
        $user = $request->user();
        if ($user && $request->hasSession()) {
            $interval = (int) config('engagement.activity_interval_minutes', 15);
            $last = (int) $request->session()->get('engagement_active_at', 0);
            if ($last < now()->subMinutes($interval)->timestamp) {
                $request->session()->put('engagement_active_at', now()->timestamp);
                rescue(fn () => DB::table('users')->where('id', $user->getAuthIdentifier())
                    ->where(fn ($q) => $q->whereNull('last_active_at')->orWhere('last_active_at', '<', now()->subMinutes($interval)))
                    ->update(['last_active_at' => now()]), null, false);
            }
        }

        return $response;
    }
}
