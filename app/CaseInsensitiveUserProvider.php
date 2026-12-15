<?php

namespace App;

use Illuminate\Auth\EloquentUserProvider;

class CaseInsensitiveUserProvider extends EloquentUserProvider
{
    public function retrieveByCredentials(array $credentials)
    {
        if ($this->createModel()->getConnection()->getDriverName() === 'pgsql') {
            foreach (['username','email'] as $column) {
                if (!isset($credentials[$column]) || !is_string($credentials[$column])) continue;
                $value = $credentials[$column];
                $credentials[$column] = fn ($query) => DatabaseDialect::equal($query,$column,$value);
            }
        }
        return parent::retrieveByCredentials($credentials);
    }
}
