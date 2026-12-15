<?php

namespace Tests\Unit;

use App\NumberFormat;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class NumberFormatTest extends TestCase
{
    public function test_money_formatting_is_string_based_and_handles_rounding(): void
    {
        $this->assertSame('₱0.00', NumberFormat::money('0'));
        $this->assertSame('₱9.00', NumberFormat::money('9'));
        $this->assertSame('₱9,000.00', NumberFormat::money('9000'));
        $this->assertSame('₱881,192.86', NumberFormat::money('881192.86'));
        $this->assertSame('₱1,234,567.89', NumberFormat::money('1234567.891'));
        $this->assertSame('-₱1,234.50', NumberFormat::money('-1234.50'));
        $this->assertSame('₱123,456,789,012,345.67', NumberFormat::money('123456789012345.67'));
        $this->assertSame('₱0.00', NumberFormat::money(null));
    }

    public function test_qty_formatting_groups_whole_and_fractional_values(): void
    {
        $this->assertSame('—', NumberFormat::qty(null));
        $this->assertSame('—', NumberFormat::qty(''));
        $this->assertSame('0', NumberFormat::qty('0'));
        $this->assertSame('9', NumberFormat::qty('9'));
        $this->assertSame('9,000', NumberFormat::qty('9000'));
        $this->assertSame('9,000.50', NumberFormat::qty('9000.50', true));
    }

    public function test_comma_submission_is_normalized_and_invalid_text_is_rejected(): void
    {
        $this->assertSame('881192.86', NumberFormat::normalizeSubmittedNumber('881,192.86'));
        $this->assertSame('-1234.50', NumberFormat::normalizeSubmittedNumber('-1,234.50'));
        $this->expectException(InvalidArgumentException::class);
        NumberFormat::normalizeSubmittedNumber('881,192pesos');
    }
}
