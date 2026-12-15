<?php

use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        \App\PostgresCompatibility::apply();
    }

    public function down(): void
    {
        throw new RuntimeException('Forward-only: preserve database integrity constraints.');
    }
};
