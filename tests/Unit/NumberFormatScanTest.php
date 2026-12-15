<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class NumberFormatScanTest extends TestCase
{
    public function test_views_and_client_scripts_do_not_reintroduce_unapproved_formatting(): void
    {
        $root = dirname(__DIR__, 2);
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/resources/views'));
        foreach ($iterator as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), '.blade.php')) $files[] = $file->getPathname();
        }
        foreach (glob($root.'/public/*.js') ?: [] as $file) $files[] = $file;

        $violations = [];
        foreach ($files as $file) {
            $contents = file_get_contents($file);
            if (preg_match('/number_format\s*\(|\.toFixed\s*\(/', $contents)) {
                $violations[] = str_replace($root.'/', '', $file);
            }
        }

        // Allowlist by design: form input values, IDs, SKUs, dates, years, phone numbers and version numbers are not scanned.

        $this->assertSame([], $violations, 'Raw PHP or JavaScript numeric formatting remains in: '.implode(', ', $violations));
    }
}
