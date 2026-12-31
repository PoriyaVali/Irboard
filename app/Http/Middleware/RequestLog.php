<?php

namespace App\Http\Middleware;

use Closure;

class RequestLog
{
    /**
     * Handle an incoming request.
     *
     * @param \Illuminate\Http\Request $request
     * @param \Closure $next
     * @return mixed
     */
    public function handle($request, Closure $next)
    {
        // A song arrives in dozens of pieces; its beginning and its end are noted.
        if ($request->method() === 'POST' && !$request->is('*/music/upload/piece')) {
            $path = $request->path();
            info("POST {$path}");
        };
        return $next($request);
    }
}
