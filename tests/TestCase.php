<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    public static function assertTestDatabase(string $driver, string $database, ?string $expectedDriver = null): void
    {
        $expectedDriver ??= \Illuminate\Support\Env::get('EXPECTED_TEST_DB_DRIVER');
        if (!in_array($expectedDriver,['mysql','mariadb','pgsql'],true) || $driver !== $expectedDriver) {
            throw new RuntimeException('Refusing database tests: the connection driver does not match the selected PHPUnit profile.');
        }
        if (!in_array($driver,['mysql','mariadb','pgsql'],true) || !str_ends_with($database,'_test')
            || ($driver !== 'pgsql' && $database !== 'davao_medcare_inventory_test')) {
            throw new RuntimeException('Refusing database tests outside a dedicated _test database.');
        }
    }

    public function createApplication()
    {
        $app = parent::createApplication();
        // This runs before RefreshDatabase boots. Verify configuration AND the write connection.
        $connection = $app['db']->connection();
        self::assertTestDatabase($connection->getDriverName(), $connection->getDatabaseName());
        self::assertTestDatabase($connection->getDriverName(), \App\DatabaseDialect::databaseName($connection));

        return $app;
    }
}
