<?php

namespace App\Http\Controllers;

use App\ActivityLog;
use App\ActivityQuery;
use App\DashboardSeries;
use App\ExcelExport;
use App\Inventory;
use App\Pagination;
use App\PermissionGrant;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReportController extends Controller
{
    private const REPORTS = [
        'stock' => 'Stock summary', 'suppliers' => 'Supplier directory', 'deliveries' => 'Delivery history',
        'expiry' => 'Expiry watch', 'activity' => 'Activity log',
    ];

    public function dashboard(Request $request)
    {
        $active = Inventory::stock()->where('i.active', true);
        $figures = Inventory::figures();
        $items = (int) $figures->items;
        $value = $figures->value;
        $low = (clone $active)->whereRaw('COALESCE(balance.available, 0) < i.reorder_level');
        $lowCount = (int) $figures->low;
        $lowItems = $low->orderBy('i.name')->limit(6)->get();
        $recentItems = (clone $active)->orderByDesc('i.id')->limit(5)->get();
        $threshold = Inventory::nearExpiryDays();
        $near = $this->expiryRows($threshold)->where('b.expiry_date', '>', Inventory::today())->count();
        $expired = Inventory::expired()->count();
        $categories = DB::table('categories as c')->join('items as i', 'i.category_id', '=', 'c.id')
            ->where('i.active', true)->selectRaw('c.name, COUNT(*) AS total')
            ->groupBy('c.id', 'c.name')->orderByDesc('total')->limit(6)->get();
        $recent = DB::table('inventory_transactions as t')->join('users as u', 'u.id', '=', 't.actor_id')
            ->when($request->user()->cannot(PermissionGrant::VIEW_ADJUSTMENTS),
                fn ($query) => $query->whereNotExists(Inventory::adjustmentRecords()->whereColumn('adjustment_record.id', 't.id')))
            ->whereNull('t.archived_at')->latest('t.id')->limit(6)->get(['t.*', 'u.name as actor']);
        $movements = $this->movements();
        $categoryValues = $this->categoryValues();
        $expiryRisk = $this->expiryRisk($threshold);
        $admin = $request->user()->can('admin');
        $orders = $admin ? DB::table('purchase_orders')->whereIn('status', ['draft', 'ordered', 'partial'])->count() : null;
        $requests = DB::table('permission_requests')->where('status', 'pending')
            ->when(! $admin, fn ($q) => $q->where('requester_id', $request->user()->id))->count();

        $currentYear = now('Asia/Manila')->year;
        $year = (int) ($request->validate(['year' => 'nullable|integer|between:1900,2100'])['year'] ?? $currentYear);
        $months = DashboardSeries::months($year);
        $allMonths = $request->validate(['all_months'=>'nullable|in:0,1'])['all_months'] ?? '0';
        $displayCount = $allMonths === '1' || $year < $currentYear ? 12
            : ($year === $currentYear ? now('Asia/Manila')->month : 6);
        $displayMonths = array_slice($months, 0, $displayCount);
        foreach ($displayMonths as $index => &$month) {
            if ($year > $currentYear || ($year === $currentYear && $index >= now('Asia/Manila')->month)) {
                $month['in'] = $month['out'] = $month['net'] = 0;
            }
        }
        unset($month);
        $monthlyTotals = [];
        foreach (['in'=>'Total in', 'out'=>'Total out', 'net'=>'Total net'] as $key=>$label) {
            $monthlyTotals[$key] = $label.': '.\App\NumberFormat::qty(array_sum(array_column($displayMonths, $key)));
        }
        $coverage = DashboardSeries::coverage();
        $history = DashboardSeries::history();
        $change = $history ? bcsub($history[29]['value'], $history[22]['value'], 6) : null;
        $annualOrders = $admin ? DashboardSeries::purchases($year) : [];
        $riskUnits = $this->expiryRisk($threshold, true);
        return response()->view('dashboard', compact('displayMonths','allMonths','displayCount','monthlyTotals','year','currentYear','months','coverage','history','change','annualOrders','riskUnits','items', 'value', 'lowCount', 'lowItems', 'recentItems', 'near',
            'expired', 'categories', 'recent', 'movements', 'categoryValues', 'expiryRisk', 'threshold',
            'orders', 'requests'))->header('Cache-Control', 'private, no-store');
    }

    private function movements(): array
    {
        $today = now('Asia/Manila')->startOfDay();
        $groups = DB::table('transaction_lines as l')->join('inventory_transactions as t', 't.id', '=', 'l.inventory_transaction_id')
            ->whereBetween('t.posted_on', [$today->copy()->subDays(6)->toDateString(), $today->toDateString()])
            ->whereIn('t.type', ['in', 'out'])
            ->selectRaw("t.posted_on, SUM(CASE WHEN t.type = 'in' THEN l.quantity ELSE 0 END) AS received,
                SUM(CASE WHEN t.type = 'out' THEN -l.quantity ELSE 0 END) AS issued")
            ->groupBy('t.posted_on')->get()->keyBy('posted_on');

        return array_map(function ($offset) use ($today, $groups) {
            $day = $today->copy()->subDays($offset);
            $record = $groups->get($day->toDateString());

            return ['label' => $day->format('D'), 'date' => $day->toDateString(),
                'received' => (int) ($record->received ?? 0), 'issued' => (int) ($record->issued ?? 0)];
        }, range(6, 0));
    }

    private function categoryValues(): array
    {
        return DB::query()->fromSub(Inventory::stock(), 'stock')
            ->where('stock.on_hand', '>', 0)
            ->selectRaw('stock.category AS label, SUM(stock.value) AS value')
            ->groupBy('stock.category_id', 'stock.category')->orderByDesc('value')->orderBy('label')
            ->get()->map(function ($category) {
                $value = is_float($category->value) ? sprintf('%.6F', $category->value) : (string) $category->value;
                $rounded = bcadd($value, '0.005', 2);

                return ['label' => $category->label, 'value' => $value,
                    'formatted' => \App\NumberFormat::money($rounded)];
            })->all();
    }

    private function expiryRisk(int $threshold, bool $units = false): array
    {
        $today = now('Asia/Manila')->startOfDay();
        $date = $today->toDateString();
        $within30 = $today->copy()->addDays(30)->toDateString();
        $windowEnd = $today->copy()->addDays(max(30, $threshold))->toDateString();
        $weight = $units ? 'b.remaining' : '1';
        $counts = Inventory::expiryTrackedBatches()->selectRaw("
            SUM(CASE WHEN b.expiry_date <= ? THEN {$weight} ELSE 0 END) AS expired,
            SUM(CASE WHEN b.expiry_date > ? AND b.expiry_date <= ? THEN {$weight} ELSE 0 END) AS within_30,
            SUM(CASE WHEN b.expiry_date > ? AND b.expiry_date <= ? THEN {$weight} ELSE 0 END) AS near,
            SUM(CASE WHEN b.expiry_date > ? THEN {$weight} ELSE 0 END) AS safe
        ", [$date, $date, $within30, $within30, $windowEnd, $windowEnd])->first();

        return [
            ['label' => 'Expired', 'count' => (int) $counts->expired],
            ['label' => 'Within 30 days', 'count' => (int) $counts->within_30],
            ['label' => $threshold > 30 ? "31–$threshold days" : '31+ days within the warning window', 'count' => (int) $counts->near],
            ['label' => 'Safe', 'count' => (int) $counts->safe],
        ];
    }

    public function report(Request $request, string $type = 'stock')
    {
        $filters = $request->validate([
            'q' => 'nullable|string|max:120', 'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d',
            'status' => 'nullable|in:all,near,expired,quarantined,low,on_order',
            'actor' => 'nullable|integer', 'action' => 'nullable|string|max:100',
            'per_page' => 'nullable|integer|in:10,25,50,100',
        ]);
        if (! empty($filters['from']) && ! empty($filters['to']) && $filters['from'] > $filters['to']) {
            throw ValidationException::withMessages(['to' => 'The To date must be on or after the From date.'])->redirectTo(url()->current());
        }
        $perPage = Pagination::perPage($request, 20);
        $status = $filters['status'] ?? 'all';
        $movements = null;
        $threshold = null;
        $total = null;
        $dateColumn = null;
        if ($type === 'activity' && ! $request->user()->can('admin')) unset($filters['actor']);
        $activityScope = $type === 'activity' ? ActivityQuery::scope($request->user()) : null;
        $queryFilters = $filters;
        if ($type === 'expiry') {
            $threshold = Inventory::nearExpiryDays();
            $queryFilters['near_expiry_days'] = $threshold;
        }
        $query = \App\ReportQueries::report($request, $type, $queryFilters);
        if ($type === 'stock') {
            $total = (clone $query)->sum(DB::raw('COALESCE(balance.on_hand, 0) * i.average_cost'));
            $movements = $this->movements();
        }
        $dateColumn = match ($type) {
            'deliveries'=>'t.posted_on', 'expiry'=>'b.expiry_date', 'activity'=>'l.created_at', default=>null,
        };

        $activitySummary = null;
        $activityActors = collect();
        $activityActions = collect();
        if ($request->query('export') === 'xlsx') {
            abort_unless(in_array($type, ['stock', 'deliveries', 'expiry', 'activity'], true), 404);

            return $this->export($query, $type, $queryFilters);
        }

        if ($type === 'stock') {
            $threshold = Inventory::nearExpiryDays();
            $categoryValues = $this->categoryValues();
            $expiryRisk = $this->expiryRisk($threshold);
        }

        $expiryWindow = $type === 'expiry' ? Inventory::nearExpiryWindow($threshold) : null;
        $rows = $query->paginate($perPage)->appends($filters);
        if ($type === 'activity') {
            $rows->setCollection(ActivityLog::decorate($rows->getCollection()));
            $activitySummary = ActivityQuery::todayTotals($activityScope);
            $activitySummary->matching = $rows->total();
            $activityActions = (clone $activityScope)->distinct()->orderBy('action')->pluck('action');
            if ($request->user()->can('admin')) {
                $activityActors = DB::table('users')->whereIn('id', (clone $activityScope)->select('actor_id'))
                    ->orderBy('name')->pluck('name', 'id');
            }
        }

        return response()->view('report', [
            'type' => $type, 'title' => self::REPORTS[$type], 'reports' => self::REPORTS,
            'categoryValues' => $categoryValues ?? [], 'expiryRisk' => $expiryRisk ?? [],
            'rows' => $rows, 'movements' => $movements, 'threshold' => $threshold,
            'total' => $total, 'status' => $status, 'filterDate' => $dateColumn !== null,
            'filters' => $filters, 'activitySummary' => $activitySummary,
            'activityActors' => $activityActors, 'activityActions' => $activityActions, 'expiryWindow'=>$expiryWindow,
        ])->header('Cache-Control', 'private, no-store');
    }

    private function export(Builder $query, string $type, array $filters)
    {
        return ExcelExport::download(...\App\ReportSheets::report($query, $type, $filters));
    }

    private function expiryRows(int $threshold)
    {
        return \App\ReportQueries::expiryRows($threshold);
    }

    public function cleanupPreview(Request $request)
    {
        $rows = Inventory::expired()->where('b.quarantined', false)->orderBy('b.id')->limit(100)
            ->get(['b.id', 'b.lot', 'b.expiry_date', 'b.remaining', 'i.name']);
        $ids = $rows->pluck('id')->all();
        $previewToken = hash('sha256', json_encode($ids, JSON_THROW_ON_ERROR));
        $request->session()->put('expiry_preview', ['token' => $previewToken, 'ids' => $ids]);

        return view('cleanup', compact('rows', 'previewToken'));
    }

    public function cleanup(Request $request)
    {
        $data = $request->validate(['confirm' => 'accepted', 'preview' => 'required|string|size:64']);
        $preview = $request->session()->get('expiry_preview', []);
        if (empty($preview['ids']) || ! hash_equals($preview['token'], $data['preview'])) {
            throw ValidationException::withMessages(['confirm' => 'Refresh the cleanup preview before confirming.']);
        }
        $ids = $preview['ids'];
        $changed = DB::transaction(function () use ($ids) {
            $eligible = Inventory::expired()->where('b.quarantined', false)->whereIn('b.id', $ids)
                ->orderBy('b.id')->lockForUpdate()->pluck('b.id');
            $count = DB::table('stock_batches')->whereIn('id', $eligible)->update(['quarantined' => true]);
            if ($count > 0) {
                Inventory::audit('expiry_cleanup', 'stock_batches', null, ['batch_ids' => $eligible->all(), 'count' => $count]);
            }

            return $count;
        }, 3);
        $request->session()->forget('expiry_preview');

        return redirect('/reports/expiry')->with('status', "$changed expired batches quarantined.");
    }

    public function expirySettings(Request $request)
    {
        $message = 'Enter a whole number of days from '.Inventory::NEAR_EXPIRY_MIN_DAYS.' to '.Inventory::NEAR_EXPIRY_MAX_DAYS.'.';
        $data = $request->validate(['near_expiry_days'=>[
            'required','integer','between:'.Inventory::NEAR_EXPIRY_MIN_DAYS.','.Inventory::NEAR_EXPIRY_MAX_DAYS,
        ]], ['near_expiry_days.required'=>$message,'near_expiry_days.integer'=>$message,'near_expiry_days.between'=>$message]);
        $days = (int) $data['near_expiry_days'];
        DB::transaction(function () use ($days) {
            $setting = DB::table('inventory_settings')->where('id',1)->lockForUpdate()->first();
            $old = $setting ? (int) $setting->near_expiry_days : Inventory::NEAR_EXPIRY_DEFAULT_DAYS;
            if (! $setting) {
                DB::table('inventory_settings')->insert(['id'=>1,'near_expiry_days'=>$days]);
            } elseif ($old !== $days) {
                DB::table('inventory_settings')->where('id',1)->update(['near_expiry_days'=>$days]);
            }
            if ($old !== $days) Inventory::audit('expiry_settings_updated','inventory_settings',1,['old'=>$old,'new'=>$days]);
        },3);

        return back()->with('status', 'Near-expiry warning set to '.$days.' days. This changes which batches are flagged; no stock records were changed.');
    }
}
