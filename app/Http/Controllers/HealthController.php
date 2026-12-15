<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\{DB, Log};
use Throwable;

class HealthController
{
    public function __invoke()
    {
        try {
            DB::select('SELECT 1');
            return response()->json(['status'=>'ok'])->header('Cache-Control','no-store');
        } catch (Throwable $error) {
            Log::error('Database health check failed',['exception_class'=>$error::class]);
            return response()->json(['status'=>'unavailable'],503)->header('Cache-Control','no-store');
        }
    }
}
