<?php

namespace Awove\Signatures;

use Closure;
use Illuminate\Http\Request;

/** Staff document props, selectors and previews must not enter shared or persistent HTTP caches. */
final class StaffHeaders
{
    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store, private, max-age=0');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }
}
