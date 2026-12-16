<?php

namespace App;

use RuntimeException;
use Throwable;

class SampleDataFailure extends RuntimeException
{
    public function __construct(public readonly array $lines)
    {
        parent::__construct('Sample data checks failed.');
    }

    public static function database(Throwable $error): string
    {
        $state = $error instanceof \Illuminate\Database\QueryException || $error instanceof \PDOException
            ? ($error->errorInfo[0] ?? $error->getCode()) : null;
        $state = is_string($state) && preg_match('/^[A-Z0-9]{5}$/D', $state) ? $state : 'unavailable';
        return '[DB] FAILED connection or transaction problem; class='.$error::class.'; SQLSTATE='.$state;
    }

    public static function label(string $value): string
    {
        return mb_substr(preg_replace('/[\x00-\x1F\x7F]/u', ' ', $value), 0, 160);
    }
}
