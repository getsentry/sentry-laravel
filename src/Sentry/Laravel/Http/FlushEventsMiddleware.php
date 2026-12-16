<?php

namespace Sentry\Laravel\Http;

use Closure;
use Illuminate\Http\Request;
use Sentry\Laravel\Integration;

class FlushEventsMiddleware
{
    /**
     * @return mixed
     */
    public function handle(Request $request, Closure $next)
    {
        return $next($request);
    }

    /**
     * @param mixed $response
     */
    public function terminate(Request $request, $response): void
    {
        Integration::flushEvents();
    }
}
