<?php

namespace App;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

class DatabaseDialect
{
    public static function databaseName(?Connection $connection = null): string
    {
        $connection ??= DB::connection();
        return (string) $connection->selectOne($connection->getDriverName() === 'pgsql'
            ? 'SELECT current_database() AS db' : 'SELECT DATABASE() AS db')->db;
    }

    public static function equal($query, string $column, mixed $value)
    {
        if ($query->getConnection()->getDriverName() === 'pgsql') {
            $grammar = $query->getConnection()->getQueryGrammar();
            return $query->whereRaw('LOWER('.$grammar->wrap($column).') = LOWER(?)',[$value]);
        }
        return $query->where($column,$value);
    }

    public static function legacyReference(Connection $connection): string
    {
        $operator = $connection->getDriverName() === 'pgsql' ? '~*' : 'REGEXP';
        return "CASE WHEN t.reference $operator '^ADJUSTMENT-[0-9A-HJKMNP-TV-Z]{26}$' THEN CONCAT('ADJUSTMENT-...',RIGHT(t.reference,5)) ELSE t.reference END";
    }
}
