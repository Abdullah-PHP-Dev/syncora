<?php

namespace App\Http\Middleware;

use App\Services\Outreach\OutreachAutoRun;
use Closure;
use Illuminate\Http\Request;

/** Admin outreach pages: after the response is sent, move pending imports and campaigns forward. */
class KickOutreachWork
{
    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);
        OutreachAutoRun::kick();

        return $response;
    }
}
