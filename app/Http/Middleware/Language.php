<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Support\Facades\App;

class Language
{
    public function handle($request, Closure $next)
    {
        $locale = $request->header('content-language');
        App::setLocale((is_string($locale) && $locale !== '') ? $locale : config('app.locale', 'en'));
        return $next($request);
    }
}
