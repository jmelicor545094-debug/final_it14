<?php

use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        \App\PostgresRls::enable();
    }

    public function down(): void
    {
        throw new RuntimeException('Forward-only: do not disable application row level security.');
    }
};
