<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class DatabaseIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_driver_and_actual_test_connection(): void
    {
        // A fresh PHP process proves the fallback without mutating PHPUnit's immutable environment.
        $process = new \Symfony\Component\Process\Process([
            PHP_BINARY,'-r',
            'require "vendor/autoload.php"; new Illuminate\Foundation\Application(getcwd()); $config = require "config/database.php"; echo $config["default"];',
        ],base_path(),['DB_CONNECTION'=>false,'DB_URL'=>false]);
        $process->mustRun();
        $this->assertSame('mysql',trim($process->getOutput()));
        $this->assertSame($this->app['db']->connection()->getDatabaseName(), \App\DatabaseDialect::databaseName());
        self::assertTestDatabase($this->app['db']->connection()->getDriverName(),\App\DatabaseDialect::databaseName());
    }

    public function test_guard_rejects_a_non_test_database_before_refresh(): void
    {
        $this->expectException(RuntimeException::class);
        self::assertTestDatabase('mysql', 'unsafe_example');
    }

    public function test_demo_seeder_populates_the_guarded_schema_and_preserves_its_existing_demo(): void
    {
        // Exercise the local-only seeder after the connection guard and inside the test transaction.
        $this->app->detectEnvironment(fn () => 'local');
        try {
            $this->seed();
            $this->seed();
            $this->assertDatabaseCount('users', 2);
            $this->assertDatabaseCount('items', 6);
            $this->assertDatabaseHas('inventory_transactions', ['type' => 'out']);
        } finally {
            $this->app->detectEnvironment(fn () => 'testing');
        }
    }
}
