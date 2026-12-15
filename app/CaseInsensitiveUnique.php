<?php

namespace App;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\DB;

class CaseInsensitiveUnique implements ValidationRule
{
    public function __construct(private string $table, private string $column, private ?int $ignore = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $query = DatabaseDialect::equal(DB::table($this->table),$this->column,$value);
        if ($this->ignore !== null) $query->where('id','<>',$this->ignore);
        if ($query->exists()) $fail('validation.unique')->translate();
    }
}
