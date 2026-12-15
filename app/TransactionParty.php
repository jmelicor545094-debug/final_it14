<?php

namespace App;

use Illuminate\Database\Query\Builder;

class TransactionParty
{
    public static function withOriginal(Builder $query): Builder
    {
        return $query->leftJoin('inventory_transactions as party_original','party_original.id','=','t.reverses_id')
            ->addSelect('party_original.reference as original_reference');
    }

    public static function describe(object $row): array
    {
        [$label,$value] = match ($row->type) {
            'in' => ['From',$row->supplier ?? null],
            'out' => ['To',$row->requester ?? null],
            'adjustment' => ['Reason',$row->notes ?? null],
            'reversal' => ['Reverses',$row->original_reference ?? null],
            default => [null,null],
        };
        return ['label'=>$label,'value'=>filled($value) ? (string) $value : null];
    }

    public static function text(object $row): string
    {
        $party = self::describe($row);
        return $party['value'] === null ? '-' : $party['label'].': '.$party['value'];
    }

    public static function legend(): string
    {
        return 'Details: From / To / Reason / Reverses';
    }
}
