<?php

namespace App;

use Closure;
use Illuminate\Database\Query\Builder;

class ReportSheets
{
    public static function spec(Builder $query, string $report, array $filters, array $headers,
        Closure $row, array $numericColumns = [], ?Closure $decorate = null): array
    {
        return compact('query','report','filters','headers','row','numericColumns','decorate');
    }

    public static function report(Builder $query, string $type, array $filters): array
    {
        switch ($type) {
            case 'stock':
                return self::stock($query, 'stock-summary', $filters);

            case 'deliveries':
                return self::spec($query, 'supplier-deliveries', $filters,
                    ['Receipt', 'Date', 'Supplier', 'Purchase order'],
                    fn ($row) => [$row->reference, $row->posted_on, $row->supplier, $row->order_reference]);

            case 'expiry':
                $filters['near_expiry_days'] = (int) ($filters['near_expiry_days'] ?? Inventory::nearExpiryDays());
                return self::spec($query, 'expiry', $filters,
                    ['SKU', 'Item', 'Internal Batch ID', 'Manufacturer lot', 'Expiry', 'Remaining', 'Status'],
                    fn ($row) => [$row->code, $row->name, Inventory::batchReference($row->id), $row->lot,
                        $row->expiry_date, $row->remaining, $row->quarantined ? 'Quarantined'
                            : ($row->expiry_date <= Inventory::today() ? 'Expired' : 'Near expiry')], [5]);

            case 'activity':
                // Do not include this download's audit entry or new entries arriving during streaming.
                $query->where('l.id', '<=', (clone $query)->max('l.id') ?? 0);

                return self::spec($query, 'activity-log', $filters,
                    ['Time', 'Actor', 'Action', 'Record', 'Details'],
                    fn ($row) => [
                        \Carbon\CarbonImmutable::parse($row->created_at, 'UTC')->setTimezone('Asia/Manila')->format('Y-m-d H:i:s'),
                        $row->actor ?? 'System',
                        ActivityLog::actionLabel($row->action),
                        $row->record_label,
                        $row->description,
                    ], [], fn ($rows) => ActivityLog::decorate($rows));
        }
    }

    public static function stock(Builder $query, string $report, array $filters): array
    {
        return self::spec($query, $report, $filters,
            ['SKU', 'Item', 'Category', 'Unit', 'Available', 'On hand', 'On order', 'Reorder level',
                'Average cost (PHP)', 'Value (PHP)', 'Status'],
            fn ($row) => [$row->code, $row->name, $row->category, $row->unit, $row->available,
                $row->on_hand, $row->on_order, $row->reorder_level, (string) $row->average_cost,
                (string) $row->value, $row->active ? 'Active' : 'Inactive'], range(4, 9));
    }

    public static function transactions(Builder $query, array $filters, bool $adjustmentHistory = false): array
    {
        $view = $filters['view'] ?? 'all';
        if ($adjustmentHistory) {
            return self::spec($query,'stock-adjustments',$filters + ['view'=>$view],
                ['Reference','Type','Date','Quantity change','Details','Recorded by','Status'],
                fn ($row) => [$row->reference,AdjustmentReference::type($row),$row->posted_on,
                    (int) $row->quantity_change,TransactionParty::text($row),
                    $row->actor,$row->archived_at ? 'Archived' : 'Posted'],[3]);
        }
        $types = ['in' => 'Stock-in', 'out' => 'Stock-out', 'adjustment' => 'Adjustment', 'reversal' => 'Reversal'];

        return self::spec($query, $adjustmentHistory ? 'stock-adjustments' : 'transactions',
            $filters + ['view' => $view], ['Reference', 'Type', 'Date', 'Details', 'Recorded by', 'Status'],
            fn ($row) => [$row->reference, $types[$row->type], $row->posted_on, TransactionParty::text($row),
                $row->actor, $row->archived_at ? 'Archived' : 'Posted']);
    }
}
