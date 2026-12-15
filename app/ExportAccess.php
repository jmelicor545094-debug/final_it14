<?php

namespace App;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class ExportAccess
{
    public function allowed(Request $request, string $path): bool
    {
        if (! $request->user()) return false;
        $route = app('router')->getRoutes()->match(Request::create($path));
        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, 'can:')) {
                [$ability,$arguments] = array_pad(explode(',', substr($middleware, 4), 2), 2, '');
                if (! Gate::forUser($request->user())->allows($ability, $arguments === '' ? [] : explode(',', $arguments))) return false;
            }
        }
        return true;
    }
}
