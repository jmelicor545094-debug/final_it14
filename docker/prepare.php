<?php

// Never print environment values, connection strings or exception messages here.
ini_set('display_errors','0');
$stage = 'bootstrap';
try {
    require dirname(__DIR__).'/vendor/autoload.php';
    $app = require dirname(__DIR__).'/bootstrap/app.php';
    $kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
    $kernel->bootstrap();
    if (!$app->environment('production') || config('app.debug') || empty(config('app.key'))
        || parse_url((string)config('app.url'),PHP_URL_SCHEME) !== 'https') {
        throw new RuntimeException('Production configuration is incomplete.');
    }
    $app->make('encrypter');
    $stage = 'database readiness';
    $ready = false;
    for ($attempt=1;$attempt<=20;$attempt++) {
        try {
            Illuminate\Support\Facades\DB::purge();
            Illuminate\Support\Facades\DB::select('SELECT 1');
            $ready = true; break;
        } catch (Throwable) {
            fwrite(STDERR,"Waiting for database ($attempt/20).\n");
            if ($attempt<20) sleep(2);
        }
    }
    if (!$ready) throw new RuntimeException('Database is unavailable.');
    foreach ([
        ['config:cache',[]],['route:cache',[]],['view:cache',[]],
        ['migrate',['--force'=>true]],
        ['db:seed',['--class'=>Database\Seeders\DeploymentSeeder::class,'--force'=>true]],
    ] as [$command,$arguments]) {
        $stage = $command;
        if ($kernel->call($command,$arguments) !== 0) throw new RuntimeException('Deployment command failed.');
        fwrite(STDERR,"Deployment step completed: $command.\n");
    }
    if (config('deployment.seed_sample_data') === true && !Database\Seeders\MedcareDavaoSampleDataSeeder::seeded()) {
        $stage = 'optional sample data';
        if ($kernel->call('medcare:seed-sample-data',['--force'=>true]) !== 0) {
            throw new RuntimeException('Optional sample data failed.');
        }
        fwrite(STDERR,"Fictional sample data ready.\n");
    }
    fwrite(STDERR,"Database ready; starting the web server.\n");
} catch (Throwable $error) {
    fwrite(STDERR,'Deployment stopped during '.$stage.' ('.$error::class.'). Check production variables, database reachability, passwords and migration approval in docs/DEPLOYMENT.md.'.PHP_EOL);
    exit(1);
}
