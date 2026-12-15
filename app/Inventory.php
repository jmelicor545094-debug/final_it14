<?php

namespace App;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class Inventory
{
    public const NEAR_EXPIRY_DEFAULT_DAYS = 90;
    public const NEAR_EXPIRY_MIN_DAYS = 1;
    public const NEAR_EXPIRY_MAX_DAYS = 365;

    public const ADJUSTMENT_REASONS = [
        'damaged' => 'Damaged',
        'expired' => 'Expired',
        'physical_count' => 'Physical count correction',
        'other' => 'Other',
    ];

    public static function audit(string $action, string $subject, ?int $id = null, array $details = []): void
    {
        DB::table('activity_logs')->insert([
            'actor_id' => auth()->id(), 'action' => $action, 'subject' => $subject,
            'subject_id' => $id, 'details' => json_encode($details, JSON_THROW_ON_ERROR), 'created_at' => now(),
        ]);
    }

    public static function today(): string
    {
        return now('Asia/Manila')->toDateString();
    }

    public static function reference(string $prefix): string
    {
        return $prefix.'-'.Str::upper((string) Str::ulid());
    }

    public static function batchReference(int $id): string
    {
        return 'BATCH-'.$id;
    }

    public static function adjustmentRecords(): Builder
    {
        return DB::table('inventory_transactions as adjustment_record')
            ->where(fn ($query) => $query->where('adjustment_record.type', 'adjustment')
                ->orWhereExists(fn ($original) => $original->from('inventory_transactions as adjustment_original')
                    ->whereColumn('adjustment_original.id', 'adjustment_record.reverses_id')
                    ->where('adjustment_original.type', 'adjustment')));
    }

    public static function expired(): Builder
    {
        return self::expiryTrackedBatches()->where('b.expiry_date', '<=', self::today());
    }

    public static function expiryTrackedBatches(): Builder
    {
        return DB::table('stock_batches as b')->join('items as i', 'i.id', '=', 'b.item_id')
            ->where('i.expiry_tracked', true)->whereNotNull('b.expiry_date')->where('b.remaining', '>', 0);
    }

    public static function nearExpiryDays(): int
    {
        return (int) (DB::table('inventory_settings')->where('id', 1)->value('near_expiry_days') ?? self::NEAR_EXPIRY_DEFAULT_DAYS);
    }

    public static function nearExpiryWindow(int $days): array
    {
        $today = now('Asia/Manila')->startOfDay();
        $cutoff = $today->copy()->addDays($days)->toDateString();
        $count = self::expiryTrackedBatches()->where('b.expiry_date','>',$today->toDateString())
            ->where('b.expiry_date','<=',$cutoff)->count();
        return ['days'=>$days,'cutoff'=>$cutoff,'count'=>$count];
    }


    public static function figures(): object
    {
        return DB::query()->fromSub(self::stock(), 'stock')->selectRaw(
            'COUNT(CASE WHEN active = TRUE THEN 1 END) AS items,
            COUNT(CASE WHEN active = TRUE AND available < reorder_level THEN 1 END) AS low,
            COUNT(CASE WHEN active = TRUE AND available = 0 THEN 1 END) AS empty_count,
            COALESCE(SUM(value), 0) AS value')->first();
    }

    public static function stock(): Builder
    {
        $balances = DB::table('stock_batches as b')->join('items as item', 'item.id', '=', 'b.item_id')
            ->selectRaw('b.item_id, SUM(b.remaining) AS on_hand,
                SUM(CASE WHEN item.active = TRUE AND b.quarantined = FALSE AND
                ((item.expiry_tracked = TRUE AND b.expiry_date > ?) OR
                (item.expiry_tracked = FALSE AND b.expiry_date IS NULL)) THEN b.remaining ELSE 0 END) AS available', [self::today()])
            ->groupBy('b.item_id');
        $incoming = DB::table('purchase_order_lines as l')->join('purchase_orders as o', 'o.id', '=', 'l.purchase_order_id')
            ->whereIn('o.status', ['ordered', 'partial'])->selectRaw('item_id, SUM(ordered - received) AS incoming')->groupBy('item_id');

        return DB::table('items as i')->join('categories as c', 'c.id', '=', 'i.category_id')
            ->leftJoinSub($balances, 'balance', 'balance.item_id', '=', 'i.id')
            ->leftJoinSub($incoming, 'pending', 'pending.item_id', '=', 'i.id')
            ->selectRaw('i.*, c.name AS category, COALESCE(balance.on_hand, 0) AS on_hand,
                COALESCE(balance.available, 0) AS available, COALESCE(pending.incoming, 0) AS on_order,
                COALESCE(balance.on_hand, 0) * i.average_cost AS value');
    }

    public function post(string $type, array $data, ?int $orderId = null): int
    {
        return DB::transaction(function () use ($type, $data, $orderId) {
            $order = $orderId ? DB::table('purchase_orders')->lockForUpdate()->find($orderId) : null;
            if ($orderId && (! $order || ! in_array($order->status, ['ordered', 'partial'], true))) {
                $this->invalid('The purchase order is closed or has not been ordered.');
            }
            $items = $this->lockItems(array_column($data['lines'], 'item_id'));
            $supplierId = $order->supplier_id ?? $data['supplier_id'] ?? null;
            if ($type === 'in' && ! $order && ! DB::table('suppliers')->where('active', true)->find($supplierId)) {
                $this->invalid('Select an active supplier.');
            }
            if ($type === 'in') {
                $this->validateReceiptBatches($data['lines'], $items);
            }
            $id = $this->transaction($type, $data + ['purchase_order_id' => $orderId], $supplierId);
            foreach ($data['lines'] as $line) {
                $item = $items->get((int) $line['item_id']);
                if (! $item->active && ! $order) {
                    $this->invalid('Item '.$item->code.' is inactive.');
                }
                if ($type === 'out') {
                    $this->issue($id, $item, (int) $line['quantity'], $data['posted_on']);
                    continue;
                }
                if ($order) {
                    $orderLine = DB::table('purchase_order_lines')->where('purchase_order_id', $orderId)
                        ->where('item_id', $item->id)->first();
                    if (! $orderLine || $orderLine->received + $line['quantity'] > $orderLine->ordered) {
                        $this->invalid('The delivery exceeds the outstanding quantity for '.$item->code.'.');
                    }
                    DB::table('purchase_order_lines')->where('id', $orderLine->id)->increment('received', (int) $line['quantity']);
                }
                $this->receive($id, $item, $line, $supplierId, $data['posted_on']);
            }
            if ($order) {
                $outstanding = DB::table('purchase_order_lines')->where('purchase_order_id', $orderId)
                    ->whereColumn('received', '<', 'ordered')->get()->mapWithKeys(fn ($line) => [
                        $line->item_id => $line->ordered - $line->received,
                    ]);
                if ($outstanding->isNotEmpty() && blank($data['notes'] ?? null)) {
                    throw ValidationException::withMessages([
                        'notes' => 'Enter a discrepancy reason when any outstanding quantity is left undelivered.',
                    ]);
                }
                $status = $outstanding->isNotEmpty() ? 'partial' : 'received';
                DB::table('purchase_orders')->where('id', $orderId)->update(['status' => $status, 'updated_at' => now()]);
                self::audit('delivery_received', 'purchase_orders', $orderId, [
                    'transaction' => $id, 'status' => $status, 'notes' => $data['notes'] ?? null,
                    'outstanding' => $outstanding->all(),
                ]);
            }
            self::audit('stock_'.$type, 'inventory_transactions', $id);

            return $id;
        }, 3);
    }

    private function validateReceiptBatches(array $lines, Collection $items): void
    {
        $errors = [];
        $position = 0;
        foreach ($lines as $index => $line) {
            $item = $items->get((int) $line['item_id']);
            $label = 'Line '.(++$position).' ('.$item->code.')';
            if (($item->batch_tracked || $item->expiry_tracked) && blank($line['lot'] ?? null)) {
                $errors["lines.$index.lot"] = "$label requires a Lot / Batch Number.";
            }
            if ((bool) $item->expiry_tracked !== filled($line['expiry_date'] ?? null)) {
                $errors["lines.$index.expiry_date"] = $item->expiry_tracked
                    ? "$label requires an expiry date."
                    : "$label must have a blank expiry date because the item is non-expiring.";
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function receive(int $id, object $item, array $line, int $supplierId, string $date): void
    {
        $quantity = (int) $line['quantity'];
        $cost = (string) $line['unit_cost'];
        $prior = $this->balance($item->id);
        $average = $this->newAverage($prior, $item->average_cost, $quantity, $cost);
        DB::table('items')->where('id', $item->id)->update(['average_cost' => $average]);
        $item->average_cost = $average;
        $batch = DB::table('stock_batches')->insertGetId([
            'item_id' => $item->id, 'supplier_id' => $supplierId,
            'lot' => blank($line['lot'] ?? null) ? null : $line['lot'],
            'expiry_date' => $line['expiry_date'] ?? null,
            'received_on' => $date, 'receipt_cost' => $cost, 'remaining' => $quantity,
        ]);
        $this->line($id, $item->id, $batch, $quantity, $cost);
    }

    private function issue(int $id, object $item, int $quantity, string $date): void
    {
        $batches = DB::table('stock_batches')->where('item_id', $item->id)->where('quarantined', false)
            ->where('remaining', '>', 0)->where('received_on', '<=', $date);
        if ($item->expiry_tracked) {
            $batches->where('expiry_date', '>', self::today())->orderBy('expiry_date');
        } else {
            $batches->whereNull('expiry_date');
        }
        foreach ($batches->orderBy('received_on')->orderBy('id')->lockForUpdate()->get() as $batch) {
            $used = min($quantity, $batch->remaining);
            DB::table('stock_batches')->where('id', $batch->id)->decrement('remaining', $used);
            $this->line($id, $item->id, $batch->id, -$used, $item->average_cost);
            $quantity -= $used;
            if ($quantity === 0) {
                return;
            }
        }
        $this->invalid('Insufficient eligible stock for '.$item->code.'.');
    }

    public function reverse(int $originalId, string $reason): int
    {
        return DB::transaction(function () use ($originalId, $reason) {
            $original = DB::table('inventory_transactions')->lockForUpdate()->find($originalId);
            abort_unless($original, 404);
            if ($original->type === 'reversal' || DB::table('inventory_transactions')->where('reverses_id', $originalId)->exists()) {
                $this->invalid('This movement cannot be reversed again.');
            }
            $order = $original->purchase_order_id
                ? DB::table('purchase_orders')->lockForUpdate()->find($original->purchase_order_id) : null;
            $lines = DB::table('transaction_lines')->where('inventory_transaction_id', $originalId)->orderByDesc('id')->get();
            $items = $this->lockItems($lines->pluck('item_id')->all());
            $id = $this->transaction('reversal', [
                'posted_on' => self::today(), 'notes' => $reason, 'reverses_id' => $originalId,
            ], $original->supplier_id);
            foreach ($lines as $line) {
                $item = $items->get($line->item_id);
                $batch = DB::table('stock_batches')->lockForUpdate()->find($line->stock_batch_id);
                $delta = -$line->quantity;
                $this->validateBatchIncrease($item, $batch, $delta);
                if ($batch->remaining + $delta < 0) {
                    $this->invalid('Some units from the original receipt have already been issued. Reverse the related issues first.');
                }
                $prior = $this->balance($item->id);
                $item->average_cost = $this->newAverage($prior, $item->average_cost, $delta, $line->unit_cost);
                DB::table('items')->where('id', $item->id)->update(['average_cost' => $item->average_cost]);
                DB::table('stock_batches')->where('id', $batch->id)->update(['remaining' => $batch->remaining + $delta]);
                $this->line($id, $item->id, $batch->id, $delta, $line->unit_cost);
                if ($order) {
                    DB::table('purchase_order_lines')->where('purchase_order_id', $order->id)
                        ->where('item_id', $item->id)->decrement('received', $line->quantity);
                }
            }
            if ($order && $order->status !== 'cancelled') {
                $receivedAny = DB::table('purchase_order_lines')->where('purchase_order_id', $order->id)
                    ->lockForUpdate()->pluck('received')->contains(fn ($quantity) => $quantity > 0);
                DB::table('purchase_orders')->where('id', $order->id)->update([
                    'status' => $receivedAny ? 'partial' : 'ordered', 'updated_at' => now(),
                ]);
                self::audit('delivery_reversed', 'purchase_orders', $order->id, ['transaction' => $id]);
            }
            self::audit('stock_reversal', 'inventory_transactions', $id, ['original' => $originalId]);

            return $id;
        }, 3);
    }

    public function reviewAdjustment(array $data): array
    {
        $batch = DB::table('stock_batches')->find($data['batch_id']);
        abort_unless($batch, 404);
        $item = DB::table('items')->find($batch->item_id);
        $delta = $this->adjustmentDelta($item, $batch, $data);

        return compact('batch', 'item', 'delta');
    }

    public function adjust(array $data): int
    {
        return DB::transaction(function () use ($data) {
            $batch = DB::table('stock_batches')->find($data['batch_id']);
            abort_unless($batch, 404);
            $item = $this->lockItems([$batch->item_id])->get($batch->item_id);
            $batch = DB::table('stock_batches')->lockForUpdate()->find($batch->id);
            $posted = DB::table('inventory_transactions')->where('reference', $data['reference'])->lockForUpdate()->first(['id']);
            if ($posted) {
                return $posted->id;
            }
            $before = (int) $batch->remaining;
            if ($before !== $data['expected_quantity']) {
                throw ValidationException::withMessages(['quantity' => 'The batch quantity changed after review. Review the current quantity before posting.'])
                    ->redirectTo(url('/adjustments'));
            }
            $delta = $this->adjustmentDelta($item, $batch, $data);
            $after = $before + $delta;
            $reason = self::ADJUSTMENT_REASONS[$data['reason']];
            $notes = $data['notes'] ?? null;
            $id = $this->transaction('adjustment', [
                'posted_on' => self::today(), 'notes' => $notes === null ? $reason : $reason.' - '.$notes,
            ], $batch->supplier_id, $data['reference']);
            DB::table('stock_batches')->where('id', $batch->id)->update([
                'remaining' => $after,
                'quarantined' => $batch->quarantined || $this->batchExpired($item, $batch),
            ]);
            $this->line($id, $item->id, $batch->id, $delta, $item->average_cost);
            self::audit('stock_adjustment', 'inventory_transactions', $id, [
                'batch_id' => $batch->id, 'reason' => $reason, 'notes' => $notes,
                'before_quantity' => $before, 'after_quantity' => $after,
            ]);

            return $id;
        }, 3);
    }

    private function adjustmentDelta(object $item, object $batch, array $data): int
    {
        $delta = (int) $data['quantity'] * ($data['direction'] === 'increase' ? 1 : -1);
        if ($data['reason'] === 'expired' && ($delta > 0 || ! $this->batchExpired($item, $batch))) {
            throw ValidationException::withMessages(['reason' => 'Choose Expired only when decreasing an expired batch.']);
        }
        if ($batch->remaining + $delta < 0) {
            throw ValidationException::withMessages(['quantity' => 'Decrease quantity cannot exceed the batch balance of '.$batch->remaining.'.']);
        }
        $this->validateBatchIncrease($item, $batch, $delta);

        return $delta;
    }

    private function batchExpired(object $item, object $batch): bool
    {
        return $item->expiry_tracked && $batch->expiry_date !== null && $batch->expiry_date <= self::today();
    }

    private function validateBatchIncrease(object $item, object $batch, int $delta): void
    {
        if ($delta > 0 && (bool) $item->expiry_tracked !== ($batch->expiry_date !== null)) {
            $this->invalid(self::batchReference($batch->id).' has an expiry rule that differs from the current item setting. Review the item setting before restoring this batch.');
        }
    }

    public function newAverage(int $prior, string $average, int $delta, string $cost): string
    {
        if ($prior + $delta === 0) {
            return '0';
        }
        $value = bcadd(bcmul((string) $prior, $average, 6), bcmul((string) $delta, $cost, 6), 6);
        if (bccomp($value, '0', 6) < 0) {
            $this->invalid('The reversal would produce a negative inventory value. Review intervening stock movements first.');
        }

        return bcadd(bcdiv($value, (string) ($prior + $delta), 7), '0.0000005', 6);
    }

    private function lockItems(array $ids): \Illuminate\Support\Collection
    {
        return DB::table('items')->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
    }

    private function balance(int $id): int
    {
        return (int) DB::table('stock_batches')->where('item_id', $id)
            ->where('remaining', '>', 0)->lockForUpdate()->pluck('remaining')->sum();
    }

    private function transaction(string $type, array $data, ?int $supplierId, ?string $reference = null): int
    {
        return DB::table('inventory_transactions')->insertGetId([
            'reference' => $reference ?? self::reference(strtoupper($type)), 'type' => $type,
            'actor_id' => auth()->id(), 'posted_on' => $data['posted_on'], 'supplier_id' => $supplierId,
            'requester' => $data['requester'] ?? null, 'notes' => $data['notes'] ?? null,
            'purchase_order_id' => $data['purchase_order_id'] ?? null, 'reverses_id' => $data['reverses_id'] ?? null,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function line(int $id, int $item, int $batch, int $quantity, string $cost): void
    {
        DB::table('transaction_lines')->insert([
            'inventory_transaction_id' => $id, 'item_id' => $item, 'stock_batch_id' => $batch,
            'quantity' => $quantity, 'unit_cost' => $cost,
        ]);
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['lines' => $message]);
    }
}
