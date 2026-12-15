<?php

namespace App;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DashboardSeries
{
    public static function months(int $year): array
    {
        $groups = DB::table('transaction_lines as l')
            ->join('inventory_transactions as t', 't.id', '=', 'l.inventory_transaction_id')
            ->whereBetween('posted_on', ["$year-01-01", "$year-12-31"])
            ->whereIn('type', ['in', 'out'])
            ->selectRaw("EXTRACT(MONTH FROM posted_on) AS month, SUM(CASE WHEN type = 'in' THEN quantity ELSE 0 END) AS incoming, SUM(CASE WHEN type = 'out' THEN -quantity ELSE 0 END) AS outgoing")
            ->groupByRaw('EXTRACT(MONTH FROM posted_on)')->get()->keyBy(fn ($row) => sprintf('%02d',(int) $row->month));

        $months = [];
        foreach (range(1, 12) as $month) {
            $group = $groups->get(sprintf('%02d', $month));
            $received = (int) ($group->incoming ?? 0);
            $issued = (int) ($group->outgoing ?? 0);
            $months[] = ['label' => date('M', mktime(0, 0, 0, $month, 1, $year)), 'in' => $received, 'out' => $issued, 'net' => $received - $issued];
        }
        return $months;
    }

    public static function coverage()
    {
        return DB::query()->fromSub(Inventory::stock(), 's')->where('active', true)
            ->selectRaw('category AS label, SUM(on_hand) AS units, SUM(reorder_level) AS target, SUM(CASE WHEN available > reorder_level THEN 1 ELSE 0 END) AS above')
            ->groupBy('category_id', 'category')->orderByDesc('units')->orderBy('label')->get()
            ->each(function ($row) {
                $row->percent = $row->target ? round(100 * $row->units / $row->target, 1) : null;
            });
    }

    public static function purchases(int $year): array
    {
        // Compare ordered and received quantities for the same PO creation-year cohort.
        $groups = DB::table('purchase_order_lines as l')->join('purchase_orders as o', 'o.id', '=', 'l.purchase_order_id')
            ->whereBetween('o.created_at', [($year - 2).'-01-01', ($year + 1).'-01-01'])
            ->whereIn('o.status', ['ordered','partial','received'])
            ->selectRaw('EXTRACT(YEAR FROM o.created_at) AS cohort, SUM(l.ordered) AS ordered, SUM(l.received) AS received')
            ->groupByRaw('EXTRACT(YEAR FROM o.created_at)')->get()->keyBy('cohort');
        return array_map(fn ($y) => ['label' => (string) $y, 'ordered' => (int) ($groups->get($y)->ordered ?? 0),
            'received' => (int) ($groups->get($y)->received ?? 0)], range($year - 2, $year));
    }

    public static function history(): array
    {
        $inventory = new Inventory();
        $stock = Inventory::stock()->get();
        $start = now('Asia/Manila')->startOfDay()->subDays(29);
        $ledger = DB::table('transaction_lines as l')->join('inventory_transactions as t', 't.id', '=', 'l.inventory_transaction_id')
            ->select('l.item_id','l.quantity','l.unit_cost','t.type','t.posted_on')->orderBy('t.posted_on')->orderBy('l.id')->cursor();
        $states = $daily = [];
        $total = '0';
        foreach ($ledger as $line) {
            [$qty,$avg] = $states[$line->item_id] ?? [0,'0'];
            if ($qty + $line->quantity < 0) {
                return [];
            }
            $old = bcmul((string) $qty, $avg, 6);
            if (in_array($line->type, ['in','reversal'], true)) {
                try {
                    $avg = $inventory->newAverage($qty, $avg, $line->quantity, (string) $line->unit_cost);
                } catch (ValidationException) {
                    return [];
                }
            } elseif (bccomp($avg, (string) $line->unit_cost, 6) !== 0) {
                // A backdated entry makes this timeline inconsistent with the posted issue cost.
                return [];
            }
            $qty += $line->quantity;
            $states[$line->item_id] = [$qty, $avg];
            $day = max($start->toDateString(), $line->posted_on);
            $delta = bcsub(bcmul((string) $qty, $avg, 6), $old, 6);
            $daily[$day] = bcadd($daily[$day] ?? '0', $delta, 6);
        }
        if (! $states) {
            return [];
        }
        foreach ($stock as $item) {
            [$qty,$avg] = $states[$item->id] ?? [0,'0'];
            if ($qty != $item->on_hand || ($qty && bccomp($avg, (string) $item->average_cost, 6) !== 0)) {
                return [];
            }
        }
        $series = [];
        for ($i = 0; $i < 30; $i++) {
            $date = $start->copy()->addDays($i)->toDateString();
            $total = bcadd($total, $daily[$date] ?? '0', 6);
            $series[] = ['label' => $date, 'value' => $total];
        }
        return $series;
    }
}
