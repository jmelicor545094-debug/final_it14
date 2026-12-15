<?php

require dirname(__DIR__,2).'/vendor/autoload.php';
$app = require dirname(__DIR__,2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$connection = Illuminate\Support\Facades\DB::connection();
try {
    if (!$app->environment('testing')) throw new RuntimeException('Wrong environment.');
    Tests\TestCase::assertTestDatabase($connection->getDriverName(),$connection->getDatabaseName());
    Tests\TestCase::assertTestDatabase($connection->getDriverName(),App\DatabaseDialect::databaseName($connection));
} catch (Throwable) {
    fwrite(STDERR,'Refusing reference allocation outside the dedicated test database.');
    exit(1);
}
echo app(App\AdjustmentReference::class)->reserve();
