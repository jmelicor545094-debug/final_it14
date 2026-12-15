<?php

namespace App;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Pagination\Paginator;

class ItemCatalog
{
    public function show(Request $request)
    {
        $filters = $request->validate([
            'q' => 'nullable|string|max:120', 'category' => 'nullable|integer', 'supplier' => 'nullable|integer',
            'status' => 'nullable|in:0,1', 'issue' => 'nullable|in:FEFO,FIFO',
            'low' => 'nullable|in:1', 'stock' => 'nullable|in:out',
            'sort' => 'nullable|in:name,category,available,value', 'direction' => 'nullable|in:asc,desc',
        ]);
        $base = DB::query()->fromSub(Inventory::stock(), 'stock');
        $low = 'available > 0 AND available <= reorder_level';
        $query = clone $base;
        if ($request->filled('q')) {
            $term = '%'.$filters['q'].'%';
            $query->where(fn ($q) => $q->whereLike('name', $term)->orWhereLike('code', $term));
        }
        foreach (['category' => 'category_id', 'status' => 'active'] as $key => $column) {
            if ($request->filled($key)) {
                $query->where($column, $filters[$key]);
            }
        }
        if ($request->filled('supplier')) {
            $query->whereExists(fn ($q) => $q->selectRaw('1')->from('stock_batches as delivery')
                ->whereColumn('delivery.item_id', 'stock.id')->where('delivery.supplier_id', $filters['supplier']));
        }
        if ($request->filled('issue')) {
            $query->where('expiry_tracked', $filters['issue'] === 'FEFO');
        }
        if ($request->boolean('low')) {
            $query->whereRaw($low);
        }
        if ($request->filled('stock')) {
            $query->where('available', 0);
        }
        $sort = $filters['sort'] ?? 'name';
        $direction = $filters['direction'] ?? 'asc';
        $query->orderBy($sort, $direction)->orderBy('id');
        if ($request->query('export') === 'xlsx') {
            return ExcelExport::stock($query, 'inventory-items', $filters);
        }

        $summary = $base->selectRaw("COUNT(*) AS total, COUNT(CASE WHEN $low THEN 1 END) AS low,
            COUNT(CASE WHEN available = 0 THEN 1 END) AS empty_count, COALESCE(SUM(value), 0) AS value")->first();
        $perPage = Pagination::perPage($request, 15);
        $rows = $query->paginate($perPage)->appends($filters);
        $today = Inventory::today();
        $until = now('Asia/Manila')->addDays(Inventory::nearExpiryDays())->toDateString();
        $batches = DB::table('stock_batches')->whereIn('item_id', $rows->pluck('id'))->where('remaining', '>', 0)
            ->groupBy('item_id')->selectRaw('item_id,
                MIN(CASE WHEN quarantined = FALSE AND expiry_date > ? THEN expiry_date END) AS next_expiry,
                MIN(CASE WHEN quarantined = FALSE AND expiry_date IS NULL THEN received_on END) AS oldest,
                SUM(CASE WHEN expiry_date <= ? THEN remaining ELSE 0 END) AS expired,
                SUM(CASE WHEN expiry_date > ? AND expiry_date <= ? THEN remaining ELSE 0 END) AS near_expiry,
                SUM(CASE WHEN quarantined = TRUE THEN remaining ELSE 0 END) AS quarantined', [$today, $today, $today, $until])
            ->get()->keyBy('item_id');
        $pageTotal = '0';
        foreach ($rows as $row) {
            $row->value = bcmul((string) $row->on_hand, (string) $row->average_cost, 6);
            $pageTotal = bcadd($pageTotal, $row->value, 6);
        }
        $categories = DB::table('categories')->orderBy('name')->pluck('name', 'id');
        $suppliers = DB::table('suppliers')->orderBy('name')->pluck('name', 'id');

        return view('items', compact('rows', 'summary', 'batches', 'pageTotal', 'filters', 'sort', 'direction', 'categories', 'suppliers'));
    }
}
