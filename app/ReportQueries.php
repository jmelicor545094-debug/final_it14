<?php

namespace App;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReportQueries
{
    public static function report(Request $request, string $type, array $filters): Builder
    {
        $term = '%'.($filters['q'] ?? '').'%';
        $status = $filters['status'] ?? 'all';
        $dateColumn = null;
        switch ($type) {
            case 'stock':
                $query = Inventory::stock()->where(fn ($q) => $q->whereLike('i.name', $term)->orWhereLike('i.code', $term)->orWhereLike('c.name', $term));
                if ($status === 'low') {
                    $query->where('i.active', true)->whereRaw('COALESCE(balance.available, 0) < i.reorder_level');
                } elseif ($status === 'on_order') {
                    $query->where('pending.incoming', '>', 0);
                }
                $query->orderBy('i.name')->orderBy('i.id');
                break;

            case 'suppliers':
                $query = DB::table('suppliers')->where(fn ($q) => $q->whereLike('name', $term)->orWhereLike('contact_person', $term))->orderBy('name');
                break;

            case 'deliveries':
                $query = DB::table('inventory_transactions as t')->join('suppliers as s', 's.id', '=', 't.supplier_id')
                    ->leftJoin('purchase_orders as o', 'o.id', '=', 't.purchase_order_id')
                    ->where('t.type', 'in')
                    ->where(fn ($q) => $q->whereLike('s.name', $term)->orWhereLike('t.reference', $term)->orWhereLike('o.reference', $term))
                    ->select('t.id', 't.posted_on', 't.reference', 's.name as supplier', 'o.reference as order_reference')
                    ->orderByDesc('t.posted_on')->orderByDesc('t.id');
                $dateColumn = 't.posted_on';
                break;

            case 'activity':
                if (! $request->user()->can('admin')) {
                    unset($filters['actor']);
                }
                $activityScope = ActivityQuery::scope($request->user());
                $query = ActivityQuery::filtered($activityScope, $filters);
                break;

            case 'expiry':
                $threshold = (int) ($filters['near_expiry_days'] ?? Inventory::nearExpiryDays());
                $query = self::expiryRows($threshold)->where(fn ($q) => $q->whereLike('i.name', $term)->orWhereLike('b.lot', $term)->orWhereLike('i.code', $term));
                if ($status === 'near') {
                    $query->where('b.expiry_date', '>', Inventory::today());
                } elseif ($status === 'expired') {
                    $query->where('b.expiry_date', '<=', Inventory::today());
                } elseif ($status === 'quarantined') {
                    $query->where('b.quarantined', true);
                }
                $dateColumn = 'b.expiry_date';
                break;
        }
        if ($dateColumn) {
            foreach (['from' => '>=', 'to' => '<='] as $filter => $operator) {
                if (! empty($filters[$filter])) {
                    $query->whereDate($dateColumn, $operator, $filters[$filter]);
                }
            }
        }

        return $query;
    }

    public static function expiryRows(int $threshold)
    {
        return Inventory::expiryTrackedBatches()
            ->where('b.expiry_date', '<=', now('Asia/Manila')->addDays($threshold)->toDateString())
            ->select('b.*', 'i.name', 'i.code')->orderBy('b.expiry_date')->orderBy('b.id');
    }

    public static function transactions(Request $request, array $filters, bool $adjustmentHistory = false): array
    {
        $query = DB::table('inventory_transactions as t')->join('users as u', 'u.id', '=', 't.actor_id')
            ->leftJoin('suppliers as s', 's.id', '=', 't.supplier_id')
            ->select('t.*', 'u.name as actor', 's.name as supplier');
        $query = TransactionParty::withOriginal($query);
        $canViewAdjustments = $request->user()->can(PermissionGrant::VIEW_ADJUSTMENTS);
        if ($adjustmentHistory) {
            $query->whereExists(Inventory::adjustmentRecords()->whereColumn('adjustment_record.id', 't.id'));
            $changes = DB::table('transaction_lines')->select('inventory_transaction_id')
                ->selectRaw('SUM(quantity) AS quantity_change')->groupBy('inventory_transaction_id');
            $query->leftJoinSub($changes,'adjustment_changes',fn ($join) =>
                $join->on('adjustment_changes.inventory_transaction_id','=','t.id'))
                ->addSelect(DB::raw('COALESCE(adjustment_changes.quantity_change,0) AS quantity_change'));
        } elseif (! $canViewAdjustments) {
            abort_if(($filters['type'] ?? null) === 'adjustment', 403);
            $query->whereNotExists(Inventory::adjustmentRecords()->whereColumn('adjustment_record.id', 't.id'));
        }
        $view = $filters['view'] ?? 'active';
        if ($view === 'active') {
            $query->whereNull('t.archived_at');
        } elseif ($view === 'archived') {
            $query->whereNotNull('t.archived_at');
        }
        if (! empty($filters['q'])) {
            $term = '%'.$filters['q'].'%';
            $query->where(function ($q) use ($term) {
                $q->whereLike('t.reference', $term)->orWhereLike('t.notes', $term)
                    ->orWhere(fn ($party) => $party->where('t.type','out')->whereLike('t.requester', $term))
                    ->orWhere(fn ($party) => $party->where('t.type','in')->whereLike('s.name', $term))
                    ->orWhere(fn ($party) => $party->where('t.type','reversal')->whereLike('party_original.reference', $term))
                    ->orWhereRaw('LOWER('.DatabaseDialect::legacyReference($q->getConnection()).') LIKE LOWER(?)',[$term]);
            });
        }
        foreach (['from' => '>=', 'to' => '<='] as $key => $operator) {
            if (! empty($filters[$key])) {
                $query->where('t.posted_on', $operator, $filters[$key]);
            }
        }
        foreach (['type' => 'type', 'actor' => 'actor_id'] as $key => $column) {
            if (! empty($filters[$key])) {
                $query->where('t.'.$column, $filters[$key]);
            }
        }
        if (! empty($filters['supplier'])) {
            $query->where('t.type','in')->where('t.supplier_id',$filters['supplier']);
        }
        if (! empty($filters['item'])) {
            $query->whereExists(fn ($q) => $q->from('transaction_lines as l')
                ->whereColumn('l.inventory_transaction_id', 't.id')->where('l.item_id', $filters['item']));
        }

        $query->orderByDesc('t.posted_on')->orderByDesc('t.id');
        return [$query,$view,$canViewAdjustments];
    }
    public static function chunks(Builder $query, int $size = 250, ?string $baseWindowId = null): \Generator
    {
        // Advance through the existing sort keys instead of rescanning a growing OFFSET.
        $orders = $query->orders;
        $last = null;
        do {
            $page = clone $query;
            if ($last !== null) {
                $page->where(function ($after) use ($orders, $last) {
                    foreach ($orders as $index => $order) {
                        $after->orWhere(function ($part) use ($orders, $last, $index, $order) {
                            for ($prefix = 0; $prefix < $index; $prefix++) {
                                $column = $orders[$prefix]['column'];
                                $key = substr($column, strrpos($column, '.') + 1);
                                $part->where($column, $last->$key);
                            }
                            $column = $order['column'];
                            $key = substr($column, strrpos($column, '.') + 1);
                            $part->where($column, $order['direction'] === 'desc' ? '<' : '>', $last->$key);
                        });
                    }
                });
            }
            if ($baseWindowId !== null) {
                // Combined transaction/activity filters reference only the base ledger.
                // Limit that ledger before resolving display labels through joins.
                $window = clone $page;
                $window->joins = null;
                $window->bindings['join'] = [];
                $window->select($baseWindowId)->limit($size);
                $ids = $window->pluck($baseWindowId);
                if ($ids->isEmpty()) break;
                $page->whereIntegerInRaw($baseWindowId, $ids->all());
            }
            $rows = $page->limit($size)->get();
            if ($rows->isEmpty()) break;
            yield $rows;
            $last = $rows->last();
        } while ($rows->count() === $size);
    }
}
