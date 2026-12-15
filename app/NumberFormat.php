<?php

namespace App;

use InvalidArgumentException;

class NumberFormat
{
    public static function money(string|int|float|null $value): string
    {
        if ($value === null || $value === '') {
            return '₱0.00';
        }

        $decimal = self::decimalString($value);
        $negative = str_starts_with($decimal, '-');
        if ($negative) {
            $decimal = substr($decimal, 1);
        }
        [$whole, $fraction] = array_pad(explode('.', $decimal, 2), 2, '');
        $whole = ltrim($whole, '0');
        if ($whole === '') {
            $whole = '0';
        }

        $raw = $whole.'.'.($fraction === '' ? '0' : $fraction);
        $fraction = str_pad(substr($fraction, 0, 3), 3, '0');
        $cents = (int) substr($fraction, 0, 2);
        if ((int) substr($fraction, 2, 1) >= 5) {
            $cents++;
        }
        if ($cents >= 100) {
            $whole = bcadd($whole, '1', 0);
            $cents = 0;
        }
        $centsText = str_pad((string) $cents, 2, '0', STR_PAD_LEFT);

        return ($negative ? '-₱' : '₱').self::groupInteger($whole).'.'.$centsText;
    }

    public static function qty(string|int|float|null $value, bool $allowFractions = false): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        $decimal = self::decimalString($value);
        $negative = str_starts_with($decimal, '-');
        if ($negative) {
            $decimal = substr($decimal, 1);
        }

        [$whole, $fraction] = array_pad(explode('.', $decimal, 2), 2, '');
        $whole = ltrim($whole, '0');
        if ($whole === '') {
            $whole = '0';
        }

        if (! $allowFractions) {
            $display = self::groupInteger($whole);
        } else {
            $display = self::groupInteger($whole).($fraction === '' ? '' : '.'.$fraction);
        }

        return ($negative ? '-' : '').$display;
    }

    public static function normalizeSubmittedNumber(mixed $value): mixed
    {
        if ($value === null || $value === '') {
            return $value;
        }
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            throw new InvalidArgumentException('Enter a numeric value using digits, commas, an optional decimal point and an optional minus sign.');
        }

        $text = trim((string) $value);
        if (! preg_match('/^\-?(?:\d{1,3}(?:,\d{3})+|\d+)(?:\.\d+)?$/', $text)) {
            throw new InvalidArgumentException('Enter a numeric value using digits, commas, an optional decimal point and an optional minus sign.');
        }

        return str_replace(',', '', $text);
    }

    private static function decimalString(string|int|float $value): string
    {
        if (is_float($value)) {
            return sprintf('%.6F', $value);
        }

        $text = trim((string) $value);
        $text = str_replace([',', ' '], '', $text);
        if (! preg_match('/^\-?\d+(?:\.\d+)?$/', $text)) {
            return '0';
        }
        return $text;
    }

    private static function groupInteger(string $value): string
    {
        if (str_contains($value, '.')) {
            [$whole, $fraction] = explode('.', $value, 2);
            $whole = self::groupInteger($whole);
            return $whole.'.'.$fraction;
        }

        $negative = str_starts_with($value, '-');
        if ($negative) {
            $value = substr($value, 1);
        }

        $groups = [];
        while (strlen($value) > 3) {
            $groups[] = substr($value, -3);
            $value = substr($value, 0, -3);
        }
        $groups[] = $value;

        return ($negative ? '-' : '').implode(',', array_reverse($groups));
    }
}
