<?php

namespace App;

use Illuminate\Http\Request;

class Pagination
{
    public const ALLOWED = [10, 25, 50, 100];

    public static function perPage(Request $request, int $default = 20): int
    {
        $request->validate(['per_page' => 'nullable|integer|in:10,25,50,100']);
        $value = $request->integer('per_page');
        return in_array($value, self::ALLOWED, true) ? $value : $default;
    }
}
