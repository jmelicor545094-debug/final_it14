<?php

namespace App\Http\Controllers;

use App\ExcelExport;
use App\Inventory;
use App\NumberFormat;
use App\PermissionGrant;
use App\Pagination;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class InventoryController extends Controller
{
    public function form(string $type)
    {
        return view('stock-form', [
            'type' => $type, 'order' => null, 'items' => Inventory::stock()->where('i.active', true)->orderBy('i.name')->get(),
            'suppliers' => DB::table('suppliers')->where('active', true)->orderBy('name')->get(),
        ]);
    }

    public function post(Request $request, Inventory $inventory, string $type)
    {
        $data = $this->movementData($request, $type, false);
        $id = $inventory->post($type, $data);

        return redirect('/transactions/'.$id)->with('status', 'Stock movement posted.');
    }

    private function movementData(Request $request, string $type, bool $linked): array
    {
        $lines = $request->input('lines', []);
        if (is_array($lines)) {
            foreach ($lines as $index => $line) {
                if (! is_array($line)) continue;
                foreach (['quantity', 'unit_cost'] as $field) {
                    if (! array_key_exists($field, $line) || $line[$field] === null || $line[$field] === '') continue;
                    try {
                        $line[$field] = NumberFormat::normalizeSubmittedNumber($line[$field]);
                    } catch (\InvalidArgumentException $e) {
                        throw ValidationException::withMessages(["lines.$index.$field" => $e->getMessage()]);
                    }
                }
                $lines[$index] = $line;
            }
            $request->merge(['lines' => $lines]);
        }

        $rules = [
            'posted_on' => 'required|date_format:Y-m-d|before_or_equal:'.Inventory::today(),
            'notes' => 'nullable|string|max:2000', 'lines' => 'required|array|min:1|max:30',
            'lines.*.item_id' => ['required', 'integer', 'exists:items,id'],
            'lines.*.quantity' => 'required|integer|min:1|max:1000000',
        ];
        if ($type === 'in') {
            $rules += [
                'lines.*.lot' => ['nullable', 'string', 'max:100', 'regex:/\A[^\r\n]+\z/'],
                'lines.*.expiry_date' => 'nullable|date_format:Y-m-d',
                'lines.*.unit_cost' => 'required|decimal:0,4|min:0|max:9999999',
            ];
            if (! $linked) {
                $rules['supplier_id'] = 'required|integer|exists:suppliers,id';
            }
        } else {
            $rules['requester'] = 'required|string|max:160';
        }

        return $request->validate($rules, [
            'lines.*.lot.string' => 'Line :position must have a single Lot / Batch Number. Add a separate line for each batch.',
            'lines.*.lot.regex' => 'Line :position must have a single Lot / Batch Number. Add a separate line for each batch.',
            'lines.*.lot.max' => 'Line :position Lot / Batch Number must be 100 characters or fewer.',
            'lines.*.expiry_date.date_format' => 'Line :position expiry date must be a valid date in YYYY-MM-DD format.',
        ]);
    }

    public function legacyTransactions(Request $request)
    {
        $view = $request->query('view','active');
        if (! in_array($view,['active','archived','all'],true)) $view = 'active';
        return redirect(url()->query('/transactions/history',
            array_replace($request->query(),['view'=>$view])),302);
    }

    public function legacyAdjustmentHistory(Request $request)
    {
        $view = $request->query('view','all');
        if (! in_array($view,['active','archived','all'],true)) $view = 'active';
        return redirect(url()->query('/transactions/adjustment-history',
            array_replace($request->query(),['view'=>$view])),302);
    }

    public function adjustmentHistory(Request $request)
    {
        return $this->index($request, adjustmentHistory: true);
    }

    public function index(Request $request, bool $adjustmentHistory = false)
    {
        if (! in_array($request->query('view','active'),['active','archived','all'],true)) {
            $request->query->set('view','active');
        }
        $filters = $request->validate([
            'q' => 'nullable|string|max:120', 'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d', 'type' => 'nullable|in:in,out,adjustment,reversal',
            'item' => 'nullable|integer', 'actor' => 'nullable|integer', 'supplier' => 'nullable|integer',
            'view' => 'nullable|in:active,archived,all', 'print' => 'nullable|in:1',
            'per_page' => 'nullable|integer|in:10,25,50,100',
        ]);
        [$query,$view,$canViewAdjustments] = \App\ReportQueries::transactions($request, $filters, $adjustmentHistory);
        $viewCounts = null;
        if ($request->query('export') !== 'xlsx') {
            [$counts] = \App\ReportQueries::transactions($request,array_replace($filters,['view'=>'all']),$adjustmentHistory);
            $totals = $counts->reorder()->select([])->selectRaw(
                'COUNT(*) AS total, COALESCE(SUM(CASE WHEN t.archived_at IS NULL THEN 1 ELSE 0 END),0) AS active, COALESCE(SUM(CASE WHEN t.archived_at IS NOT NULL THEN 1 ELSE 0 END),0) AS archived'
            )->first();
            $viewCounts = ['active'=>(int) $totals->active,'archived'=>(int) $totals->archived,'all'=>(int) $totals->total];
        }
        if ($request->query('export') === 'xlsx') {
            return ExcelExport::download(...\App\ReportSheets::transactions($query, $filters + ['view'=>$view], $adjustmentHistory));
        }

        return response()->view('transactions', [
            'rows' => $query->paginate(isset($filters['print']) ? 100 : Pagination::perPage($request, 15))->appends($filters),
            'items' => DB::table('items')->orderBy('name')->pluck('name', 'id'),
            'suppliers' => DB::table('suppliers')->orderBy('name')->pluck('name', 'id'),
            'actors' => DB::table('users')->orderBy('name')->pluck('name', 'id'), 'mode' => $view,
            'canViewAdjustments' => $canViewAdjustments,
            'adjustmentHistory' => $adjustmentHistory, 'viewCounts'=>$viewCounts,
            'filters' => $filters,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function receipt(Request $request, int $id)
    {
        $receiptQuery = DB::table('inventory_transactions as t')->join('users as u', 'u.id', '=', 't.actor_id')
            ->leftJoin('suppliers as s', 's.id', '=', 't.supplier_id')
            ->select('t.*', 'u.name as actor', 's.name as supplier');
        $transaction = \App\TransactionParty::withOriginal($receiptQuery)->where('t.id',$id)->first();
        abort_unless($transaction, 404);
        $isAdjustment = Inventory::adjustmentRecords()->where('adjustment_record.id', $id)->exists();
        if ($isAdjustment) {
            abort_unless($request->user()->can(PermissionGrant::VIEW_ADJUSTMENTS), 403);
        }
        $lines = DB::table('transaction_lines as l')->join('items as i', 'i.id', '=', 'l.item_id')
            ->join('stock_batches as b', 'b.id', '=', 'l.stock_batch_id')
            ->where('l.inventory_transaction_id', $id)->orderBy('l.id')
            ->select('l.*', 'i.name', 'i.code', 'i.unit', 'b.lot', 'b.expiry_date')->get();
        $reversal = DB::table('inventory_transactions')->where('reverses_id', $id)->first();

        return response()->view('receipt', compact('transaction', 'lines', 'reversal', 'isAdjustment'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function archive(Request $request, int $id)
    {
        $data = $request->validate(['archived' => 'required|boolean']);
        DB::transaction(function () use ($id, $data) {
            $record = DB::table('inventory_transactions')->lockForUpdate()->find($id);
            abort_unless($record, 404);
            if ((bool) $record->archived_at !== (bool) $data['archived']) {
                DB::table('inventory_transactions')->where('id', $id)->update(['archived_at' => $data['archived'] ? now() : null]);
                Inventory::audit($data['archived'] ? 'archived' : 'restored', 'inventory_transactions', $id);
            }
        });

        return back()->with('status', 'Archive status saved.');
    }

    public function reverse(Request $request, Inventory $inventory, int $id)
    {
        $data = $request->validate(['reason' => 'required|string|max:2000']);
        $reversal = $inventory->reverse($id, $data['reason']);

        return redirect('/transactions/'.$reversal)->with('status', 'Reversal posted.');
    }

    public function adjustForm()
    {
        $batches = DB::table('stock_batches as b')->join('items as i', 'i.id', '=', 'b.item_id')
            ->orderBy('i.name')->orderByDesc('b.received_on')->get(['b.*', 'i.name']);

        return view('adjustment', compact('batches'));
    }

    public function adjust(Request $request, Inventory $inventory)
    {
        if ($request->filled('quantity')) {
            try {
                $request->merge(['quantity' => NumberFormat::normalizeSubmittedNumber($request->input('quantity'))]);
            } catch (\InvalidArgumentException $e) {
                throw ValidationException::withMessages(['quantity' => $e->getMessage()]);
            }
        }

        if ($request->has('confirmation')) {
            $confirmation = $request->validate(['confirmation' => 'required|string|max:16000'])['confirmation'];
            try {
                $data = Crypt::decrypt($confirmation);
            } catch (DecryptException) {
                $data = null;
            }
            if (! is_array($data) || ($data['purpose'] ?? null) !== 'stock_adjustment'
                || ($data['actor_id'] ?? null) !== $request->user()->id || ($data['expires_at'] ?? 0) <= now()->timestamp) {
                throw ValidationException::withMessages(['confirmation' => 'Review this adjustment again before posting.'])
                    ->redirectTo(url('/adjustments'));
            }
            $request->merge($data);
            $id = $inventory->adjust($data);

            return redirect('/transactions/'.$id)->with('status', 'Stock adjustment posted.');
        }

        $data = $request->validate([
            'batch_id' => 'required|integer|exists:stock_batches,id',
            'direction' => 'required|in:increase,decrease',
            'quantity' => 'required|integer|min:1|max:1000000',
            'reason' => ['required', Rule::in(array_keys(Inventory::ADJUSTMENT_REASONS))],
            'notes' => 'required_if:reason,other|nullable|string|max:2000',
        ], [
            'direction.required' => 'Choose Increase or Decrease.',
            'reason.required' => 'Choose a reason for the adjustment.',
            'notes.required_if' => 'Enter an explanation when you select Other.',
        ]);
        $review = $inventory->reviewAdjustment($data);
        $confirmation = Crypt::encrypt($data + [
            'purpose' => 'stock_adjustment',
            'actor_id' => $request->user()->id,
            'expires_at' => now()->addMinutes(15)->timestamp,
            'expected_quantity' => (int) $review['batch']->remaining,
            'reference' => app(\App\AdjustmentReference::class)->reserve(),
        ]);
        $request->flash();

        return view('adjustment-review', $review + compact('data', 'confirmation'));
    }

    public function orders(Request $request)
    {
        $query = DB::table('purchase_orders as o')->join('suppliers as s', 's.id', '=', 'o.supplier_id')
            ->select('o.*', 's.name as supplier');
        if ($request->filled('q')) {
            $term = '%'.$request->string('q')->limit(120, '').'%';
            $query->where(fn ($q) => $q->whereLike('o.reference', $term)->orWhereLike('s.name', $term));
        }
        if (in_array($request->query('status'), ['draft', 'ordered', 'partial', 'received', 'cancelled'], true)) {
            $query->where('o.status', $request->query('status'));
        }

        return view('orders', ['rows' => $query->latest('o.id')->paginate(Pagination::perPage($request, 15))->withQueryString()]);
    }

    public function orderForm()
    {
        $items = Inventory::stock()->where('i.active', true)->orderBy('i.name')->orderBy('i.id')->get();
        $suppliers = DB::table('suppliers')->where('active', true)->orderBy('name')->get();

        return response()->view('order-form', compact('items', 'suppliers'))->header('Cache-Control', 'private, no-store');
    }

    public function saveOrder(Request $request)
    {
        $lines = $request->input('lines', []);
        if (is_array($lines)) {
            foreach ($lines as $index => $line) {
                if (! is_array($line) || ! array_key_exists('quantity', $line)) continue;
                try {
                    $line['quantity'] = NumberFormat::normalizeSubmittedNumber($line['quantity']);
                } catch (\InvalidArgumentException $e) {
                    throw ValidationException::withMessages(["lines.$index.quantity" => $e->getMessage()]);
                }
                $lines[$index] = $line;
            }
            $request->merge(['lines' => $lines]);
        }
        $data = $request->validate([
            'supplier_id' => ['required', 'integer', Rule::exists('suppliers', 'id')->where('active', true)],
            'notes' => 'nullable|string|max:2000', 'lines' => 'required|array|min:1|max:30',
            'lines.*.item_id' => ['required', 'integer', 'distinct', Rule::exists('items', 'id')->where('active', true)],
            'lines.*.quantity' => 'required|integer|min:1|max:1000000',
        ], ['lines.*.item_id.exists' => 'Choose an active inventory item.']);
        [$id, $reference] = DB::transaction(function () use ($data) {
            $ids = array_column($data['lines'], 'item_id');
            $activeItems = DB::table('items')->whereIn('id', $ids)->where('active', true)
                ->orderBy('id')->lockForUpdate()->get(['id']);
            if ($activeItems->count() !== count($ids)) {
                throw ValidationException::withMessages(['lines' => 'Choose active inventory items.']);
            }
            $reference = Inventory::reference('PO');
            $id = DB::table('purchase_orders')->insertGetId([
                'reference' => $reference, 'supplier_id' => $data['supplier_id'],
                'actor_id' => auth()->id(), 'notes' => $data['notes'] ?? null, 'status' => 'draft',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach ($data['lines'] as $line) {
                DB::table('purchase_order_lines')->insert([
                    'purchase_order_id' => $id, 'item_id' => $line['item_id'], 'ordered' => $line['quantity'],
                ]);
            }
            Inventory::audit('order_created', 'purchase_orders', $id, ['status' => 'draft']);

            return [$id, $reference];
        }, 3);

        if (! $request->user()->can('admin')) {
            return redirect('/orders/create')->with('status', "Draft purchase order $reference created.");
        }

        return redirect('/orders/'.$id)->with('status', 'Draft purchase order created.');
    }

    public function order(int $id)
    {
        $order = $this->getOrder($id);
        $items = $this->orderLines($id)->get()->keyBy('id');
        $receipts = DB::table('inventory_transactions')->where('purchase_order_id', $id)->latest('id')->get();
        $history = DB::table('activity_logs as l')->leftJoin('users as u', 'u.id', '=', 'l.actor_id')
            ->where('l.subject', 'purchase_orders')->where('l.subject_id', $id)
            ->latest('l.id')->get(['l.*', 'u.name as actor']);

        return view('order', compact('order', 'items', 'receipts', 'history'));
    }

    private function getOrder(int $id)
    {
        $order = DB::table('purchase_orders as o')->join('suppliers as s', 's.id', '=', 'o.supplier_id')
            ->select('o.*', 's.name as supplier')->where('o.id', $id)->first();
        abort_unless($order, 404);

        return $order;
    }

    private function orderLines(int $id)
    {
        return DB::table('purchase_order_lines as l')->join('items as i', 'i.id', '=', 'l.item_id')
            ->where('l.purchase_order_id', $id)->select('i.*', 'l.ordered', 'l.received')->orderBy('i.name');
    }

    public function orderStatus(Request $request, int $id)
    {
        $data = $request->validate(['status' => 'required|in:ordered,cancelled', 'reason' => 'required_if:status,cancelled|nullable|string|max:2000']);
        DB::transaction(function () use ($id, $data) {
            $order = DB::table('purchase_orders')->lockForUpdate()->find($id);
            abort_unless($order, 404);
            $allowed = $data['status'] === 'ordered' ? ['draft'] : ['draft', 'ordered', 'partial'];
            if (! in_array($order->status, $allowed, true)) {
                throw ValidationException::withMessages(['status' => 'That status change is unavailable.']);
            }
            DB::table('purchase_orders')->where('id', $id)->update(['status' => $data['status'], 'updated_at' => now()]);
            Inventory::audit('order_status_changed', 'purchase_orders', $id, $data + ['previous' => $order->status]);
        });

        return back()->with('status', 'Purchase order updated.');
    }

    public function receiveForm(int $id)
    {
        $order = $this->getOrder($id);
        abort_unless(in_array($order->status, ['ordered', 'partial'], true), 409);
        $items = $this->orderLines($id)->whereColumn('l.received', '<', 'l.ordered')->get();

        return view('stock-form', ['type' => 'in', 'order' => $order, 'items' => $items, 'suppliers' => collect()]);
    }

    public function receive(Request $request, Inventory $inventory, int $id)
    {
        $data = $this->movementData($request, 'in', true);
        $transaction = $inventory->post('in', $data, $id);

        return redirect('/transactions/'.$transaction)->with('status', 'Delivery received.');
    }
}
