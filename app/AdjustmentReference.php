<?php

namespace App;

use Illuminate\Support\Facades\DB;

class AdjustmentReference
{
    // Reserve during review, outside the later stock-posting transaction.
    // Committed reservations are never reclaimed, including abandoned reviews.
    public function reserve(): string
    {
        return DB::transaction(function () {
            $sequence = DB::table('adjustment_reference_sequences')->where('id',1);
            $row = (clone $sequence)->lockForUpdate()->first();
            if (! $row) throw new \RuntimeException('The adjustment reference sequence has not been initialized.');
            do {
                $sequence->increment('last_number');
                $number = (clone $sequence)->value('last_number');
                $reference = 'ADJ-'.str_pad((string) $number,6,'0',STR_PAD_LEFT);
            } while (DatabaseDialect::equal(DB::table('inventory_transactions'),'reference',$reference)->exists());
            return $reference;
        },3);
    }

    public static function display(string $reference): string
    {
        return preg_match('/^ADJUSTMENT-[0-9A-HJKMNP-TV-Z]{26}$/D',$reference)
            ? 'ADJUSTMENT-...'.substr($reference,-5) : $reference;
    }

    public static function type(object $row): string
    {
        if ($row->type === 'reversal') return 'Reversal';
        return match (true) {
            $row->quantity_change > 0 => 'Increase',
            $row->quantity_change < 0 => 'Decrease',
            default => 'Adjustment',
        };
    }
}
