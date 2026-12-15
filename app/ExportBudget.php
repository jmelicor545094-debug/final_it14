<?php

namespace App;

class ExportBudget
{
    private float $started;
    private int $memory;
    private int $seconds;

    public function __construct()
    {
        $this->started = microtime(true);
        $setting = trim(ini_get('memory_limit'));
        $this->memory = $setting === '-1' ? PHP_INT_MAX : self::bytes($setting);
        $webLimit = (int) ini_get('max_execution_time');
        $configured = max(1, (int) config('exports.all_reports_seconds', 300));
        $this->seconds = $webLimit > 0 ? max(1, min($configured, $webLimit - 5)) : $configured;
    }

    private static function bytes(string $setting): int
    {
        return (int) ((float) $setting * match (strtolower(substr($setting, -1))) {
            'g'=>1024 ** 3, 'm'=>1024 ** 2, 'k'=>1024, default=>1,
        });
    }

    public function remaining(): float
    {
        return max(0.1, $this->seconds - (microtime(true) - $this->started));
    }

    public function check(): void
    {
        if (memory_get_usage(true) > $this->memory * .8 || microtime(true) - $this->started >= $this->seconds) {
            throw new \RuntimeException('Workbook resource budget exceeded.');
        }
    }
}
