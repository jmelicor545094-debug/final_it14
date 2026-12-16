<?php

namespace App;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ActivityLog
{
    private const REDACTED_KEYS = [
        'password', 'password_confirmation', 'token', 'reset_token', 'secret', 'hash', 'confirmation',
        'csrf', 'authorization', 'credential', 'credentials', 'session', 'cookie', 'api_key', 'private_key',
        'app_key', 'access_key', 'signing_key', 'passphrase', 'passwd', 'bearer',
    ];

    private const ACTION_LABELS = [
        'davao_sample_seeded_v1' => 'Sample data generated',
        'login' => 'Login', 'logout' => 'Logout', 'excel_export' => 'Excel export',
        'stock_in' => 'Stock in', 'stock_out' => 'Stock out', 'stock_adjustment' => 'Adjustment',
        'stock_reversal' => 'Stock reversal', 'delivery_received' => 'Delivery received',
        'delivery_reversed' => 'Delivery reversed', 'order_created' => 'Order created',
        'order_status_changed' => 'Order status changed', 'created' => 'Record created',
        'updated' => 'Record updated', 'user_created' => 'User created', 'user_updated' => 'User updated',
        'profile_updated' => 'Profile updated', 'password_changed' => 'Password changed',
        'password_reset' => 'Password reset', 'email_changed' => 'Email changed',
        'account_deactivated' => 'Account deactivated', 'archived' => 'Archived', 'restored' => 'Restored',
        'expiry_cleanup' => 'Expiry cleanup', 'expiry_settings_updated' => 'Expiry settings updated',
        'request_submitted' => 'Request submitted', 'request_approved' => 'Request approved',
        'request_rejected' => 'Request rejected', 'permission_grant_revoked' => 'Permission revoked',
    ];

    public static function redactedKeys(): array
    {
        return self::REDACTED_KEYS;
    }

    public static function actionLabel(string $action): string
    {
        return self::ACTION_LABELS[$action] ?? ucfirst(str_replace('_', ' ', $action));
    }

    public static function describe(string $action, mixed $details = null, array $filterNames = []): string
    {
        $payload = is_array($details) ? $details : json_decode((string) $details, true);
        if (! is_array($payload)) {
            $payload = filled($details) ? ['note' => is_scalar($details) ? (string) $details : 'Unavailable'] : [];
        }

        $payload = self::clean($payload);

        return match ($action) {
            'davao_sample_seeded_v1' => 'Generated fictional Davao demonstration inventory.',
            'login' => 'Signed in.',
            'logout' => 'Signed out.',
            'password_reset' => 'Reset a password.',
            'password_changed' => 'Changed a password.',
            'email_changed' => 'Changed an email address.',
            'account_deactivated' => 'Deactivated an account.',
            'profile_updated' => 'Updated the account profile.',
            'excel_export' => self::describeExport($payload, $filterNames),
            'stock_in', 'stock_out' => 'Recorded a '.str_replace('_', '-', $action).'.'
                .($payload ? ' '.self::describeUnknown($payload) : ''),
            'stock_reversal' => 'Reversed a stock movement.',
            'stock_adjustment' => self::describeAdjustment($payload),
            'delivery_received' => self::describeDelivery($payload),
            'delivery_reversed' => 'Reversed a delivery receipt.',
            'order_created' => 'Created a purchase-order draft.',
            'order_status_changed' => self::describeStatusChange($payload),
            'created', 'updated' => self::describeRecordChange($action, $payload),
            'user_created', 'user_updated' => self::describeUserChange($action, $payload),
            'archived' => 'Archived an inventory transaction.',
            'restored' => 'Restored an inventory transaction.',
            'expiry_cleanup' => self::describeExpiryCleanup($payload),
            'expiry_settings_updated' => self::describeExpirySettings($payload),
            'request_submitted' => 'Submitted a permission request.',
            'request_approved' => 'Approved a permission request.',
            'request_rejected' => 'Rejected a permission request.',
            'permission_grant_revoked' => self::describeGrantRevoked($payload),
            default => self::describeUnknown($payload),
        };
    }

    public static function decorate(Collection $rows): Collection
    {
        $stockIds = $rows->where('subject', 'inventory_transactions')->whereIn('action', ['stock_in', 'stock_out'])->pluck('subject_id')->filter()->unique()->values();
        $movements = collect();
        if ($stockIds->isNotEmpty()) {
            $movements = DB::table('transaction_lines as l')
                ->join('items as i', 'i.id', '=', 'l.item_id')
                ->whereIn('l.inventory_transaction_id', $stockIds)
                ->select('l.inventory_transaction_id', 'l.quantity', 'l.stock_batch_id', 'i.name')->orderBy('l.id')
                ->get()->groupBy('inventory_transaction_id');
        }

        $exportFilters = $rows->where('action', 'excel_export')->map(fn ($row) =>
            data_get(json_decode((string) $row->details, true), 'filters', []));
        $names = [];
        foreach (['category'=>'categories', 'supplier'=>'suppliers'] as $key => $table) {
            $ids = $exportFilters->pluck($key)->filter(fn ($id) => is_scalar($id) && ctype_digit((string) $id))->unique();
            if ($ids->isNotEmpty()) {
                $names[$key] = DB::table($table)->whereIn('id', $ids)->pluck('name', 'id')->all();
            }
        }
        return $rows->map(function ($row) use ($movements, $names) {
            $description = self::describe($row->action, $row->details, $names);
            if ($row->subject === 'inventory_transactions' && in_array($row->action, ['stock_in', 'stock_out'], true) && $movements->has($row->subject_id)) {
                $parts = $movements->get($row->subject_id)->map(function ($line) {
                    $qty = NumberFormat::qty(abs((float) $line->quantity));
                    return $qty.' '.$line->name.' ('.Inventory::batchReference($line->stock_batch_id).')';
                })->all();
                $verb = $row->action === 'stock_in' ? 'stock-in' : 'stock-out';
                $description = 'Recorded '.$verb.' of '.implode(', ', $parts).'.';
            }
            $row->description = $description;
            $row->detail_summary = mb_strlen($description) > 180 ? mb_substr($description, 0, 180).'…' : $description;
            $row->detail_long = mb_strlen($description) > 180 ? $description : null;
            $row->record_label = self::recordLabel($row);
            $row->record_url = self::recordUrl($row);
            return $row;
        });
    }

    public static function recordLabel(object $row): string
    {
        $id = $row->subject_id ?? null;
        $detail = json_decode((string) ($row->details ?? ''), true);
        if (! is_array($detail)) $detail = [];

        return match ($row->subject) {
            'reports' => ($detail['report'] ?? null) === 'inventory-items' ? 'Inventory items' : (is_string($detail['report'] ?? null) ? self::reportLabel((string) $detail['report']).' report' : 'Report'),
            'inventory_transactions' => $row->subject_transaction_name ?? ('Transaction #'.($id ?? '—')),
            'purchase_orders' => $row->subject_order_name ?? ('Purchase order #'.($id ?? '—')),
            'items' => $row->subject_item_name ?? ('Inventory item #'.($id ?? '—')),
            'categories' => $row->subject_category_name ?? ('Category #'.($id ?? '—')),
            'suppliers' => $row->subject_supplier_name ?? ('Supplier #'.($id ?? '—')),
            'users' => trim('User #'.($id ?? '-').' '.($row->subject_user_name ?? '')),
            'stock_batches' => 'Batch '.($id ? Inventory::batchReference((int) $id) : '—'),
            'permission_requests' => 'Permission request #'.($id ?? '—'),
            'inventory_settings' => 'Inventory settings',
            default => ucwords(str_replace('_', ' ', (string) $row->subject)).($id ? ' #'.$id : ''),
        };
    }

    public static function recordUrl(object $row): ?string
    {
        $id = $row->subject_id ?? null;
        if ($row->subject === 'reports') {
            $report = data_get(json_decode((string) $row->details, true), 'report');
            $paths = ['all-reports'=>'/reports/stock', 'stock-summary'=>'/reports/stock', 'inventory-items'=>'/catalog/items',
                'expiry'=>'/reports/expiry', 'activity-log'=>'/reports/activity', 'transactions'=>'/transactions/history',
                'supplier-deliveries'=>'/reports/deliveries', 'stock-adjustments'=>'/transactions/adjustment-history'];
            return is_string($report) && isset($paths[$report]) ? url($paths[$report]) : null;
        }
        if (! $id) return null;
        $role = auth()->user()?->role;

        return match ($row->subject) {
            'inventory_transactions' => ! empty($row->subject_transaction_name) ? url('/transactions/'.$id) : null,
            'purchase_orders' => $role === 'admin' && ! empty($row->subject_order_name) ? url('/orders/'.$id) : null,
            'items' => $role === 'admin' && ! empty($row->subject_item_name) ? url('/catalog/items/edit/'.$id) : null,
            'categories' => $role === 'admin' && ! empty($row->subject_category_name) ? url('/catalog/categories/edit/'.$id) : null,
            'suppliers' => $role === 'admin' && ! empty($row->subject_supplier_name) ? url('/catalog/suppliers/edit/'.$id) : null,
            'users' => $role === 'admin' && ! empty($row->subject_user_name) ? url('/users/edit/'.$id) : null,
            default => null,
        };
    }

    private static function reportLabel(string $report): string
    {
        return match ($report) {
            'stock-summary' => 'Stock summary', 'inventory-items' => 'Inventory items',
            'supplier-deliveries' => 'Supplier deliveries', 'expiry' => 'Expiry watch',
            'activity-log' => 'Activity log', 'all-reports'=>'All reports', default => ucwords(str_replace('-', ' ', $report)),
        };
    }

    private static function describeExport(array $payload, array $filterNames): string
    {
        if (($payload['report'] ?? '') === 'all-reports') {
            $count = count($payload['sheets'] ?? []);
            return 'Exported all reports to Excel ('.$count.' sheets). Date range: '
                .($payload['filters']['from'] ?? '').' to '.($payload['filters']['to'] ?? '').'.';
        }
        $report = self::reportLabel((string) ($payload['report'] ?? 'report'));
        $filters = $payload['filters'] ?? [];
        if (! is_array($filters) || $filters === []) return 'Exported '.$report.' to Excel. Filters: none.';
        $labels = [];
        foreach ($filters as $key => $value) {
            if ($value === null || $value === '') continue;
            $name = match ($key) {
                'q' => 'search', 'status' => 'status', 'actor' => 'actor', 'action' => 'action',
                'category' => 'category', 'supplier' => 'supplier', 'from' => 'from', 'to' => 'to',
                default => str_replace('_', ' ', (string) $key),
            };
            if (is_array($value)) {
                $value = self::describeUnknown($value);
            }
            $labels[] = $name.' '.($filterNames[$key][$value] ?? $value);
        }
        return 'Exported '.$report.' to Excel. Filters: '.($labels ? implode(', ', $labels) : 'none').'.';
    }

    private static function describeExpirySettings(array $payload): string
    {
        if (isset($payload['old'],$payload['new'])) {
            return 'Changed the near-expiry warning from '.NumberFormat::qty($payload['old']).' to '.NumberFormat::qty($payload['new']).' days.';
        }
        if (isset($payload['near_expiry_days'])) {
            return 'Set the near-expiry warning to '.NumberFormat::qty($payload['near_expiry_days']).' days.';
        }
        return 'Updated the expiry warning threshold.';
    }

    private static function describeAdjustment(array $payload): string
    {
        $before = $payload['before_quantity'] ?? null;
        $after = $payload['after_quantity'] ?? null;
        $batch = $payload['batch_id'] ?? null;
        $reason = $payload['reason'] ?? null;
        $parts = ['Adjusted stock'];
        if ($before !== null && $after !== null) $parts[] = 'from '.NumberFormat::qty($before).' to '.NumberFormat::qty($after).' units';
        if ($batch !== null) $parts[] = 'for batch '.Inventory::batchReference((int) $batch);
        if ($reason) $parts[] = 'Reason: '.trim((string) $reason);
        if (! empty($payload['notes'])) $parts[] = 'Note: '.trim((string) $payload['notes']);
        return implode('. ', $parts).'.';
    }

    private static function describeDelivery(array $payload): string
    {
        $text = 'Received a purchase-order delivery.';
        if (! empty($payload['notes'])) $text .= ' Note: '.trim((string) $payload['notes']);
        return $text;
    }

    private static function describeStatusChange(array $payload): string
    {
        $status = $payload['status'] ?? null;
        return $status ? 'Changed purchase-order status to '.str_replace('_', ' ', (string) $status).'.' : 'Changed a purchase-order status.';
    }

    private static function describeRecordChange(string $action, array $payload): string
    {
        $name = $payload['name'] ?? null;
        return ($action === 'created' ? 'Created' : 'Updated').' '.($name ? '“'.$name.'”' : 'a record').'.';
    }

    private static function describeUserChange(string $action, array $payload): string
    {
        $name = $payload['name'] ?? null;
        return ($action === 'user_created' ? 'Created' : 'Updated').' '.($name ? 'user “'.$name.'”' : 'a user').'.';
    }

    private static function describeExpiryCleanup(array $payload): string
    {
        $count = $payload['count'] ?? null;
        return $count !== null ? 'Quarantined '.NumberFormat::qty($count).' expired batches.' : 'Ran expired-batch cleanup.';
    }

    private static function describeGrantRevoked(array $payload): string
    {
        $reason = $payload['reason'] ?? null;
        return 'Revoked a permission grant.'.($reason ? ' Reason: '.$reason : '');
    }

    private static function clean(array $payload): array
    {
        $safe = [];
        foreach ($payload as $key => $value) {
            $normalized = preg_replace('/[^a-z0-9]/', '', strtolower((string) $key));
            foreach (self::REDACTED_KEYS as $sensitive) {
                if (str_contains($normalized, str_replace('_', '', $sensitive))) {
                    continue 2;
                }
            }
            if (is_string($value)) {
                $nested = json_decode($value, true);
                if (is_array($nested)) {
                    $value = self::describeUnknown(self::clean($nested));
                } else {
                    $value = preg_replace('/\b(password|passwd|token|secret|authorization|api[_ -]?key|hash)\s*[:=]\s*[^,;\n]+/i', '[redacted]', $value);
                    $value = preg_replace('/\bBearer\s+\S+|\$2[aby]\$\d{2}\$[.\/A-Za-z0-9]{53}|\$argon2\S+|\b[a-f\d]{32,128}\b/i', '[redacted]', $value);
                    $value = str_replace(['{','}'], '', $value);
                }
            }
            $safe[$key] = is_array($value) ? self::clean($value) : $value;
        }
        return $safe;
    }

    private static function describeUnknown(array $payload): string
    {
        $pairs = [];
        foreach ($payload as $key => $value) {
            if (is_array($value)) {
                if ($value === []) continue;
                $value = rtrim(self::describeUnknown($value), '.');
            } elseif (is_numeric($value) && in_array($key, ['quantity','before_quantity','after_quantity'], true)) {
                $value = NumberFormat::qty($value);
            } elseif (is_numeric($value) && in_array($key, ['unit_cost','value','average_cost'], true)) {
                $value = NumberFormat::money($value);
            } elseif (is_bool($value)) {
                $value = $value ? 'yes' : 'no';
            }
            $pairs[] = ucfirst(str_replace('_', ' ', (string) $key)).': '.trim((string) $value);
        }
        return $pairs ? implode('. ', $pairs).'.' : 'No additional details.';
    }
}
