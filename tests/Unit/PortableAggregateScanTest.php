<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class PortableAggregateScanTest extends TestCase
{
    private function unsafeAggregates(string $php): array
    {
        $bad = [];
        foreach (token_get_all($php) as $token) {
            if (!is_array($token) || !in_array($token[0],[T_CONSTANT_ENCAPSED_STRING,T_ENCAPSED_AND_WHITESPACE],true)) continue;
            preg_match_all('/\b(SUM|AVG|MIN|MAX|COUNT)\s*\(\s*\(*\s*([^()]*)\)/i',$token[1],$matches,PREG_SET_ORDER);
            foreach ($matches as $match) {
                $argument = trim(str_replace(['`','"'],'',$match[2]));
                if (preg_match('/\bCASE\b/i',$argument)) continue;
                $comparison = preg_match('/[=<>!]|\bIS\s+(?:NOT\s+)?NULL\b|\b(?:LIKE|ILIKE|BETWEEN)\b/i',$argument);
                $boolean = strtoupper($match[1]) !== 'COUNT' && preg_match('/^(?:[a-z_]\w*\.)?(?:active|quarantined|expiry_tracked|batch_tracked)$/i',$argument);
                if ($comparison || $boolean) $bad[] = $token[2].': '.$match[0];
            }
        }
        return $bad;
    }

    public function test_application_aggregates_never_sum_bare_conditions_or_boolean_columns(): void
    {
        $failures = [];
        $root = dirname(__DIR__,2).'/app';
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root)) as $file) {
            if ($file->getExtension() !== 'php') continue;
            foreach ($this->unsafeAggregates(file_get_contents($file->getPathname())) as $failure) {
                $failures[] = $file->getPathname().':'.$failure;
            }
        }
        $this->assertSame([],$failures,'Use CASE WHEN for conditional aggregates.');
    }

    public function test_scanner_distinguishes_conditions_from_numeric_aggregates(): void
    {
        $unsafe = "<?php \$sql = 'SUM(t.archived_at IS NULL), AVG(qty > 0), MAX(active), COUNT(qty = 1), SUM((archived_at IS NOT NULL))';";
        $safe = "<?php \$sql = 'SUM(CASE WHEN qty > 0 THEN 1 ELSE 0 END), COUNT(CASE WHEN active = TRUE THEN 1 END), SUM(qty), AVG(cost)';";
        $this->assertCount(5,$this->unsafeAggregates($unsafe));
        $this->assertSame([],$this->unsafeAggregates($safe));
    }
}
