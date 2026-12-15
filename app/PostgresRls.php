<?php

namespace App;

use Illuminate\Support\Facades\DB;
use RuntimeException;

class PostgresRls
{
    public static function enable(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') return;
        // Only regular/partitioned application tables in public; never auth/storage or extension tables.
        $tables = DB::select("SELECT c.relname AS name FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace
            WHERE n.nspname='public' AND c.relkind IN ('r','p')
            AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid='pg_class'::regclass AND d.objid=c.oid AND d.deptype='e') ORDER BY c.relname");
        $grammar = DB::connection()->getQueryGrammar();
        foreach ($tables as $table) {
            if (DB::table('pg_policies')->where('schemaname','public')->where('tablename',$table->name)->exists()) {
                throw new RuntimeException('Existing public-table policies require review before applying default-deny RLS.');
            }
            DB::statement('ALTER TABLE '.$grammar->wrapTable('public.'.$table->name).' ENABLE ROW LEVEL SECURITY');
        }
    }
}
