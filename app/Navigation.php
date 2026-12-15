<?php

namespace App;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use LogicException;

class Navigation
{
    public static function binding(Route $route): string|array
    {
        $name = $route->getName();
        $identity = $name !== null && !str_starts_with($name,'generated::') ? $name : $route->uri();
        return config('navigation.routes')[$identity]
            ?? throw new LogicException('No navigation module assignment for '.$identity);
    }

    public static function page(Request $request): string
    {
        $binding = self::binding($request->route());
        if (is_array($binding)) {
            $value = $request->route($binding['parameter']) ?? ($binding['default'] ?? null);
            $page = $binding['pages'][$value] ?? throw new LogicException('Unknown navigation page parameter.');
        } else $page = $binding;
        // Low stock is an existing filtered Inventory page, with its own Monitoring home.
        if ($page === 'items' && $request->boolean('low')) $page = 'low-stock';
        if (!isset(config('navigation.pages')[$page])) throw new LogicException('Unknown navigation page '.$page);
        return $page;
    }

    public static function module(Request $request): string
    {
        return config('navigation.pages')[self::page($request)]['module'];
    }

    public static function activeDestination(Request $request): string
    {
        $pages = config('navigation.pages');
        $page = self::page($request);
        while (isset($pages[$page]['parent'])) $page = $pages[$page]['parent'];
        return RibbonLinks::destination($pages[$page]['path']);
    }

    public static function tabs(User $user): array
    {
        $tabs = [];
        foreach (config('navigation.pages') as $page) {
            if (!isset($page['path'],$page['group'])) continue;
            if (isset($page['ability']) && !$user->can($page['ability'])) continue;
            $tabs[$page['module']][$page['group']][$page['path']] = [$page['label'],$page['icon']];
        }
        return array_filter(array_map([RibbonLinks::class,'groups'],$tabs));
    }
}
