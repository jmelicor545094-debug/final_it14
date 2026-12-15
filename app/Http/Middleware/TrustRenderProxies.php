<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\Middleware\TrustProxies;

class TrustRenderProxies extends TrustProxies
{
    public function handle(Request $request, Closure $next)
    {
        // Render is the only production ingress. Local XAMPP retains the original proxy rules.
        $this->proxies = app()->environment('production') ? '*' : null;
        $this->headers = Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_HOST
            | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO;
        return parent::handle($request,$next);
    }
}
