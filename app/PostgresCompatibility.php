<?php

namespace App;

use Illuminate\Support\Facades\DB;

class PostgresCompatibility
{
    // Columns that were case-insensitive unique values under utf8mb4_unicode_ci.
    public const UNIQUE_TEXT = [
        'users'=>['username','email'], 'categories'=>['name','category_code'], 'suppliers'=>['name'],
        'items'=>['code'], 'purchase_orders'=>['reference'], 'inventory_transactions'=>['reference'],
        'item_sku_reservations'=>['code'], 'password_reset_tokens'=>['email'],
    ];
    public const UNSIGNED32 = [
        'jobs'=>['reserved_at','available_at','created_at'], 'items'=>['reorder_level'],
        'purchase_order_lines'=>['ordered','received'], 'stock_batches'=>['remaining'],
    ];
    public const UNSIGNED16 = [
        'inventory_settings'=>['near_expiry_days'], 'permission_requests'=>['duration_hours'],
        'permission_grants'=>['duration_hours'],
    ];
    public const UNSIGNED8 = ['jobs'=>['attempts'],'item_sku_sequences'=>['id'],'adjustment_reference_sequences'=>['id']];

    public const NONNEGATIVE_BIGINT = [
        'users'=>['id'], 'sessions'=>['user_id'], 'jobs'=>['id'], 'failed_jobs'=>['id'],
        'categories'=>['id'], 'suppliers'=>['id'], 'items'=>['id','category_id'],
        'purchase_orders'=>['id','supplier_id','actor_id'],
        'purchase_order_lines'=>['id','purchase_order_id','item_id'],
        'stock_batches'=>['id','item_id','supplier_id'],
        'inventory_transactions'=>['id','actor_id','supplier_id','purchase_order_id','reverses_id'],
        'transaction_lines'=>['id','inventory_transaction_id','item_id','stock_batch_id'],
        'permission_requests'=>['id','requester_id','reviewer_id'],
        'activity_logs'=>['id','actor_id','subject_id'], 'inventory_settings'=>['id'],
        'item_sku_reservations'=>['user_id','category_id'],
        'permission_grants'=>['id','request_id','user_id','approved_by','revoked_by'],
        'item_sku_sequences'=>['last_number'], 'adjustment_reference_sequences'=>['last_number'],
    ];

    public static function apply(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') return;
        $grammar = DB::connection()->getQueryGrammar();
        foreach (self::UNIQUE_TEXT as $table=>$columns) foreach ($columns as $column) {
            $index = $grammar->wrap('medcare_ci_'.$table.'_'.$column);
            DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS '.$index.' ON '.$grammar->wrapTable('public.'.$table)
                .' (LOWER('.$grammar->wrap($column).'))');
        }
        foreach ([[self::UNSIGNED32,'BIGINT','4294967295'],[self::UNSIGNED16,'INTEGER','65535'],[self::UNSIGNED8,null,'255']] as [$tables,$type,$maximum]) {
            foreach ($tables as $table=>$columns) foreach ($columns as $column) {
                $name = $grammar->wrapTable('public.'.$table);
                $field = $grammar->wrap($column);
                if ($type !== null) DB::statement("ALTER TABLE $name ALTER COLUMN $field TYPE $type");
                $check = $grammar->wrap('medcare_unsigned_'.$table.'_'.$column);
                DB::statement("ALTER TABLE $name ADD CONSTRAINT $check CHECK ($field >= 0 AND $field <= $maximum)");
            }
        }
        // PostgreSQL BIGINT remains signed; preserve nonnegative IDs/counters without changing foreign-key types.
        foreach (self::NONNEGATIVE_BIGINT as $table=>$columns) foreach ($columns as $column) {
            $name = $grammar->wrapTable('public.'.$table);
            $field = $grammar->wrap($column);
            $check = $grammar->wrap('medcare_nonnegative_'.$table.'_'.$column);
            DB::statement("ALTER TABLE $name ADD CONSTRAINT $check CHECK ($field >= 0)");
        }
    }
}
