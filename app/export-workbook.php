<?php

// The parent receives process errors, including a hard PHP resource failure, before sending headers.
require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

try {
    $manifest = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
    config(['exports.all_reports_seconds'=>$manifest['seconds']]);
    $actor = new \App\Models\User;
    $actor->forceFill(['username'=>$manifest['actor']['username']]);
    \Illuminate\Support\Facades\Auth::setUser($actor);
    $problem = app(\App\ExcelRuntime::class)->problem();
    if ($problem !== null) {
        fwrite(STDERR, 'EXCEL_DEPENDENCY:'.$problem);
        exit(2);
    }
    \App\AllReportsWorkbook::write($manifest, $argv[2]);
    echo json_encode(['peak_memory_bytes'=>memory_get_peak_usage(true)], JSON_THROW_ON_ERROR);
} catch (\Throwable $error) {
    fwrite(STDERR, get_class($error).': '.$error->getMessage());
    exit(1);
}
