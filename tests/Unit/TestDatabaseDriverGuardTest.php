<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RuntimeException;

class TestDatabaseDriverGuardTest extends TestCase
{
    public function test_expected_driver_and_test_suffix_are_both_required(): void
    {
        foreach (['mysql','mariadb','pgsql'] as $driver) {
            \Tests\TestCase::assertTestDatabase($driver,'davao_medcare_inventory_test',$driver);
            $this->addToAssertionCount(1);
        }
        foreach ([['mysql','davao_medcare_inventory_test','pgsql'],['pgsql','davao_medcare_inventory_test','mysql'],
            ['pgsql','application','pgsql'],['mysql','application','mysql'],['pgsql','davao_medcare_inventory_test','invalid']] as $arguments) {
            try {
                \Tests\TestCase::assertTestDatabase(...$arguments);
                $this->fail('Unsafe test connection was accepted.');
            } catch (RuntimeException $error) {
                $this->assertStringContainsString('Refusing database tests',$error->getMessage());
            }
        }
    }
}
