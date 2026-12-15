<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Portable read-only equivalent of the previous REGEXP / CAST AS UNSIGNED maximum.
        // No table definition, existing reference or already-run MariaDB schema is changed.
        $last = '0';
        foreach (DB::table('inventory_transactions')->select('reference')->orderBy('id')->cursor() as $row) {
            if (preg_match('/^ADJ-([0-9]+)$/iD',$row->reference,$match) && bccomp($match[1],$last,0) > 0) {
                $last = $match[1];
            }
        }
        Schema::create('adjustment_reference_sequences', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedBigInteger('last_number')->default(0);
        });
        DB::table('adjustment_reference_sequences')->insert(['id'=>1,'last_number'=>$last]);
    }

    public function down(): void
    {
        throw new RuntimeException('This migration is forward-only; preserve the reference sequence.');
    }
};
