<?php

namespace App;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class ActivityQuery
{
    public static function scope(User $user): Builder
    {
        return DB::table('activity_logs as l')
            ->when(! $user->can('admin'), fn ($q) => $q->where('l.actor_id', $user->id));
    }

    private static function midnight(string $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date, 'Asia/Manila')->startOfDay();
    }

    public static function todayTotals(Builder $scope): object
    {
        $start = self::midnight(Inventory::today());
        return (clone $scope)->where('l.created_at', '>=', $start->utc())
            ->where('l.created_at', '<', $start->addDay()->utc())
            ->selectRaw("COUNT(*) AS today, COUNT(CASE WHEN action = 'login' THEN 1 END) AS signins,
                COUNT(CASE WHEN action = 'excel_export' THEN 1 END) AS exports")->first();
    }

    public static function filtered(Builder $scope, array $filters): Builder
    {
        $query = (clone $scope)->leftJoin('users as u', 'u.id', '=', 'l.actor_id')->select('l.*', 'u.name as actor');
        foreach ([
            'users' => ['user','name'], 'items' => ['item','name'], 'categories' => ['category','name'],
            'suppliers' => ['supplier','name'], 'purchase_orders' => ['order','reference'],
            'inventory_transactions' => ['transaction','reference'],
        ] as $table => [$type, $column]) {
            $alias = 'subject_'.$type;
            $query->leftJoin("$table as $alias", fn ($join) => $join->on("$alias.id", '=', 'l.subject_id')
                ->where('l.subject', $table))->addSelect("$alias.$column as {$alias}_name");
        }
        foreach (['actor'=>'l.actor_id', 'action'=>'l.action'] as $key => $column) {
            if (filled($filters[$key] ?? null)) {
                $query->where($column, $filters[$key]);
            }
        }
        if (! empty($filters['from'])) {
            $query->where('l.created_at', '>=', self::midnight($filters['from'])->utc());
        }
        if (! empty($filters['to'])) {
            $query->where('l.created_at', '<', self::midnight($filters['to'])->addDay()->utc());
        }
        $term = trim($filters['q'] ?? '');
        if ($term !== '') {
            // Search exactly the visible text, after role/date filtering and redaction.
            $ids = [];
            (clone $query)->chunkById(250, function ($rows) use ($term, &$ids) {
                foreach (ActivityLog::decorate($rows) as $row) {
                    foreach ([$row->actor ?? 'System', $row->action, ActivityLog::actionLabel($row->action),
                        $row->record_label, $row->description] as $text) {
                        if (mb_stripos($text, $term) !== false) {
                            $ids[] = $row->id;
                            break;
                        }
                    }
                }
            }, 'l.id', 'id');
            $query->whereIntegerInRaw('l.id', $ids);
        }
        return $query->latest('l.created_at')->latest('l.id');
    }
}
