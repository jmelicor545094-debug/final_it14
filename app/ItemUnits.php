<?php

namespace App;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ItemUnits
{
    // A form-only token prevents TrimStrings/ConvertEmptyStringsToNull from rewriting legacy units.
    public const CURRENT = '__existing_unit__';

    public static function formValue(string $unit): string
    {
        return $unit === '' || trim($unit) !== $unit ? self::CURRENT : $unit;
    }

    public static function allowed(?object $item): array
    {
        $values = array_keys(config('units'));
        if ($item !== null) $values[] = self::formValue($item->unit);
        return array_values(array_unique($values));
    }

    public static function hint(string $unit): string
    {
        if ($unit === '') return 'Select a unit to describe the reorder level.';
        $label = config('units')[$unit] ?? null;
        return 'Counted in '.($label === null ? $unit : strtolower(Str::plural($label)));
    }

    public static function hasHistory(int $id): bool
    {
        return DB::table('items as unit_item')->where('unit_item.id',$id)
            ->where(function ($query) {
                foreach (['stock_batches','transaction_lines','purchase_order_lines'] as $table) {
                    $query->orWhereExists(fn ($history) => $history->from($table)
                        ->whereColumn($table.'.item_id','unit_item.id'));
                }
            })->exists();
    }
}
