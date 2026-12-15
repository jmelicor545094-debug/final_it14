<?php

namespace App\Http\Controllers;

use App\Inventory;
use App\Pagination;
use App\ItemSku;
use App\NumberFormat;
use App\PermissionGrant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Hash};
use Illuminate\Validation\{Rule, ValidationException};
use NumberFormatter;

class ManagementController extends Controller
{
    private const CLINICAL_EQUIPMENT_CODE = 'CE';

    public function catalog(Request $request, string $type)
    {
        if ($type === 'items') {
            return app(\App\ItemCatalog::class)->show($request);
        }
        $query = DB::table($type)->orderBy('name');
        if ($request->filled('q')) {
            $query->whereLike('name', '%'.$request->string('q')->limit(120, '').'%');
        }
        if (in_array($request->query('status'), ['1', '0'], true)) {
            $query->where('active', (int) $request->query('status'));
        }

        return view('catalog', ['type' => $type, 'rows' => $query->paginate(Pagination::perPage($request, 15))->withQueryString()]);
    }

    public function catalogForm(Request $request, ItemSku $skus, string $type, ?int $id = null)
    {
        $record = $id ? DB::table($type)->find($id) : null;
        abort_if($id && ! $record, 404);
        $categories = $type === 'items'
            ? DB::table('categories')->where(fn ($q) => $q->where('active', true)->orWhere('id', $record->category_id ?? 0))->orderBy('name')->get()
            : collect();
        $clinicalEquipmentId = $categories->firstWhere('category_code', self::CLINICAL_EQUIPMENT_CODE)?->id;

        $preview = null;
        $token = $request->old('sku_reservation');
        $oldCategory = $request->old('category_id');
        if ($type === 'items' && ! $record && $request->old('sku_mode') === 'auto'
            && is_string($token) && is_numeric($oldCategory)) {
            $preview = $skus->findPreview($token, (int) $oldCategory, $request->user()->id);
        }

        $unitLocked = $type === 'items' && $record && \App\ItemUnits::hasHistory($record->id);
        return view('catalog-form', compact('type', 'record', 'categories', 'preview', 'clinicalEquipmentId', 'unitLocked'));
    }

    public function previewItemSku(Request $request, ItemSku $skus)
    {
        $data = $request->validate(['category_id' => 'required|integer']);

        return response()->json($skus->reserve((int) $data['category_id'], $request->user()->id));
    }

    public function saveCatalog(Request $request, ItemSku $skus, string $type, ?int $id = null)
    {
        if ($type === 'items' && $request->filled('reorder_level')) {
            try {
                $request->merge(['reorder_level' => NumberFormat::normalizeSubmittedNumber($request->input('reorder_level'))]);
            } catch (\InvalidArgumentException $e) {
                throw ValidationException::withMessages(['reorder_level' => $e->getMessage()]);
            }
        }

        $unitRecord = $type === 'items' && $id ? DB::table('items')->find($id) : null;
        abort_if($type === 'items' && $id && ! $unitRecord,404);
        if ($unitRecord && ! $request->has('unit') && \App\ItemUnits::hasHistory($id)) {
            $request->merge(['unit'=>\App\ItemUnits::formValue($unitRecord->unit)]);
        }
        $rules = ['active' => 'required|boolean', 'name' => ['required', 'string', 'max:160']];
        if ($type === 'items') {
            $rules += [
                'category_id' => 'required|integer|exists:categories,id',
                'unit' => ['required','string','max:255',Rule::in(\App\ItemUnits::allowed($unitRecord))],
                'reorder_level' => 'required|integer|min:0|max:1000000',
                'expiry_tracked' => $id === null ? 'sometimes|required|boolean' : 'required|boolean',
                'batch_tracked' => 'sometimes|required|boolean',
                'description' => 'nullable|string|max:1500',
            ];
            if ($id === null) {
                $rules['code'] = ['required_if:sku_mode,auto,custom', 'nullable', 'string', 'max:60', new \App\CaseInsensitiveUnique('items','code')];
                $rules['sku_mode'] = ['sometimes', 'required', Rule::in(['auto', 'custom'])];
                $rules['sku_reservation'] = ['required_if:sku_mode,auto', 'nullable', 'uuid'];
            }
        } else {
            $rules['name'][] = new \App\CaseInsensitiveUnique($type,'name',$id);
            $rules += $type === 'categories' ? ['description' => 'nullable|string|max:1500'] : [
                'contact_person' => 'nullable|string|max:120', 'phone' => 'nullable|string|max:50',
                'email' => 'nullable|email|max:255', 'address' => 'nullable|string|max:255',
                'delivery_schedule' => 'nullable|string|max:255',
            ];
            if ($type === 'categories' && $id === null) {
                $rules['category_code'] = [
                    'required', 'string', 'max:24', 'regex:/\A[A-Z0-9]+\z/', new \App\CaseInsensitiveUnique('categories','category_code'),
                ];
            }
        }
        $data = $request->validate($rules,['unit.in'=>'Choose a unit from the list.','unit.required'=>'Select a unit of measure.']);
        $reservationId = ($data['sku_mode'] ?? null) === 'auto' ? $data['sku_reservation'] : null;
        unset($data['sku_mode'], $data['sku_reservation']);
        DB::transaction(function () use ($type, $data, $id, $skus, $reservationId, $request) {
            $original = $id ? DB::table($type)->lockForUpdate()->find($id) : null;
            abort_if($id && ! $original, 404);
            if ($type === 'items' && $original) {
                if ($data['unit'] === \App\ItemUnits::CURRENT) $data['unit'] = $original->unit;
                if ($data['unit'] !== $original->unit) {
                    if (\App\ItemUnits::hasHistory($id)) {
                        throw ValidationException::withMessages(['unit'=>'Locked because this item has stock history']);
                    }
                    if (! array_key_exists($data['unit'],config('units'))) {
                        throw ValidationException::withMessages(['unit'=>'Choose a unit from the list.']);
                    }
                }
            }
            $category = null;
            if ($type === 'items' && $original && (bool) $original->expiry_tracked !== (bool) $data['expiry_tracked']
                && DB::table('stock_batches')->where('item_id', $id)->where('remaining', '>', 0)->exists()) {
                throw ValidationException::withMessages([
                    'expiry_tracked' => 'Change expiry tracking when this item has no stock on hand, or create a separate item for stock with a different expiry rule.',
                ]);
            }
            if ($type === 'items' && (int) ($original->category_id ?? 0) !== (int) $data['category_id']) {
                $category = DB::table('categories')->where('active', true)->find($data['category_id']);
                if (! $category) {
                    throw ValidationException::withMessages(['category_id' => 'Select an active category.']);
                }
            }
            if ($type === 'items' && ! $original && ! array_key_exists('expiry_tracked', $data)) {
                if ($category->category_code !== self::CLINICAL_EQUIPMENT_CODE) {
                    throw ValidationException::withMessages(['expiry_tracked' => 'Choose an expiry tracking setting for this item.']);
                }
                $data['expiry_tracked'] = false;
            }
            if ($original) {
                DB::table($type)->where('id', $id)->update($data + ['updated_at' => now()]);
            } else {
                $attributes = $data + ['created_at' => now(), 'updated_at' => now()];
                $id = $type === 'items'
                    ? $skus->insert($attributes, $category->category_code, $reservationId, $request->user()->id)
                    : DB::table($type)->insertGetId($attributes);
            }
            Inventory::audit($original ? 'updated' : 'created', $type, $id, ['name' => $data['name'], 'active' => (bool) $data['active']]);
        }, 3);

        return redirect('/catalog/'.$type)->with('status', 'Record saved.');
    }

    public function users(Request $request)
    {
        $term = '%'.$request->string('q')->limit(120, '').'%';
        $rows = DB::table('users')->where(fn ($q) => $q->whereLike('name', $term)
            ->orWhereLike('username', $term)->orWhereLike('email', $term))
            ->orderBy('name')->paginate(Pagination::perPage($request, 15))->withQueryString();

        return view('users', compact('rows'));
    }

    public function userForm(?int $id = null)
    {
        $record = $id ? DB::table('users')->find($id) : null;
        abort_if($id && ! $record, 404);

        return view('user-form', compact('record'));
    }

    public function saveUser(Request $request, ?int $id = null)
    {
        $data = $request->validate(AccessController::profileRules() + [
            'username' => ['required', 'alpha_dash:ascii', 'max:80', new \App\CaseInsensitiveUnique('users','username',$id)],
            'email' => ['required', 'email', 'max:255', new \App\CaseInsensitiveUnique('users','email',$id)],
            'role' => 'required|in:admin,staff', 'active' => 'required|boolean',
            'password' => [($id ? 'nullable' : 'required'), 'string', 'min:10', 'max:72'],
        ]);
        if ($id === auth()->id() && ($data['role'] !== 'admin' || ! $data['active'])) {
            throw ValidationException::withMessages(['role' => 'You cannot deactivate or remove your own administrator role.']);
        }
        DB::transaction(function () use ($id, $data) {
            $administrator = DB::table('users')->where('role', 'admin')->where('active', true)
                ->lockForUpdate()->find(auth()->id());
            abort_unless($administrator, 403);
            $original = $id ? DB::table('users')->lockForUpdate()->find($id) : null;
            abort_if($id && ! $original, 404);
            if (empty($data['password'])) {
                unset($data['password']);
            } else {
                $data['password'] = Hash::make($data['password']);
                $data['remember_token'] = null;
            }
            if ($original) {
                if ($original->email !== $data['email']) {
                    $data['email_verified_at'] = null;
                }
                DB::table('users')->where('id', $id)->update($data + ['updated_at' => now()]);
                if (! $data['active'] || isset($data['password'])) {
                    DB::table('sessions')->where('user_id', $id)->delete();
                }
            } else {
                $id = DB::table('users')->insertGetId($data + ['created_at' => now(), 'updated_at' => now()]);
            }
            Inventory::audit($original ? 'user_updated' : 'user_created', 'users', $id, [
                'role' => $data['role'], 'active' => (bool) $data['active'],
            ]);
        }, 3);

        return redirect('/users')->with('status', 'User saved.');
    }

    public function permissions(Request $request)
    {
        $query = DB::table('permission_requests as p')->join('users as u', 'u.id', '=', 'p.requester_id')
            ->leftJoin('users as r', 'r.id', '=', 'p.reviewer_id')
            ->leftJoin('permission_grants as g', 'g.request_id', '=', 'p.id')
            ->leftJoin('users as grant_reviewer', 'grant_reviewer.id', '=', 'g.approved_by')
            ->leftJoin('users as grant_revoker', 'grant_revoker.id', '=', 'g.revoked_by')
            ->select('p.*', 'u.name as requester',
                'r.name as reviewer', 'g.permission as grant_permission', 'g.approved_at as grant_approved_at',
                'g.expires_at as grant_expires_at', 'g.duration_hours as grant_duration_hours',
                'g.decision_note as grant_note', 'grant_reviewer.name as grant_reviewer',
                'g.revoked_at as grant_revoked_at', 'g.revocation_reason as grant_revocation_reason',
                'grant_revoker.name as grant_revoker');
        if (! $request->user()->can('admin')) {
            $query->where('p.requester_id', auth()->id());
        }
        $status = $request->query('status');
        $status = in_array($status, ['pending', 'approved', 'rejected'], true) ? $status : 'all';
        if ($status !== 'all') {
            $query->where('p.status', $status);
        }
        $search = $request->query('q');
        $search = is_string($search) ? mb_substr(trim($search), 0, 120) : '';
        if ($search !== '') {
            $term = '%'.$search.'%';
            $query->where(fn ($q) => $q->whereLike('u.name', $term)->orWhereLike('p.request_type', $term));
        }

        return response()->view('permissions', [
            'rows' => $query->latest('p.created_at')->orderByDesc('p.id')->paginate(Pagination::perPage($request, 12))->withQueryString(),
            'status' => $status,
            'search' => $search,
            'hasFilters' => $status !== 'all' || $search !== '',
            'requestTypes' => config('permission_requests.types', []),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function requestPermission(Request $request)
    {
        $types = config('permission_requests.types', []);
        if ($types === []) {
            throw ValidationException::withMessages(['request_type' => 'Request types have not been configured.']);
        }
        $data = $request->validate([
            'request_type' => ['required', 'string', 'max:100', Rule::in($types)],
            'details' => 'required|string|max:2000',
        ], ['request_type.in' => 'Choose a request type from the list.']);
        DB::transaction(function () use ($data) {
            $id = DB::table('permission_requests')->insertGetId($data + [
                'requester_id' => auth()->id(), 'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
                'permission' => $data['request_type'] === PermissionGrant::REQUEST_TYPE ? PermissionGrant::CREATE_PURCHASE_ORDERS : null,
            ]);
            Inventory::audit('request_submitted', 'permission_requests', $id);
        });

        return redirect('/permissions')->with('status', 'Request submitted. Status is Pending.');
    }

    public function decision(Request $request, int $id)
    {
        $data = $request->validate([
            'status' => 'required|in:approved,rejected',
            'decision_note' => 'required_if:status,rejected|nullable|string|max:2000',
        ], ['decision_note.required_if' => 'Enter a note when rejecting a request.']);
        DB::transaction(function () use ($data, $id) {
            $record = DB::table('permission_requests')->lockForUpdate()->find($id);
            abort_if($data['status'] === 'approved' && $record && (int) $record->requester_id === (int) auth()->id(), 403);
            if (! $record || $record->status !== 'pending') {
                throw ValidationException::withMessages(['status' => 'This request has already been resolved or is unavailable.']);
            }
            $reviewedAt = now('UTC');
            if ($data['status'] === 'approved' && $record->request_type === PermissionGrant::REQUEST_TYPE
                && $record->permission === PermissionGrant::CREATE_PURCHASE_ORDERS) {
                PermissionGrant::grantPurchaseOrderCreation($record, auth()->id(), $data['decision_note'] ?? null, $reviewedAt);
            }
            DB::table('permission_requests')->where('id', $id)->update($data + [
                'reviewer_id' => auth()->id(), 'decided_at' => $reviewedAt, 'updated_at' => $reviewedAt,
            ]);
            Inventory::audit('request_'.$data['status'], 'permission_requests', $id);
        }, 3);

        return back()->with('status', 'Decision recorded.');
    }

    public function revokePermission(Request $request, int $id)
    {
        $data = $request->validate(['reason' => 'required|string|max:2000'], [
            'reason.required' => 'Enter a reason for revoking access.',
        ]);

        DB::transaction(function () use ($id, $data) {
            $record = DB::table('permission_requests')->lockForUpdate()->find($id);
            abort_unless($record, 404);
            $revokedAt = now('UTC');
            $grant = PermissionGrant::activePurchaseOrderGrants()->where('request_id', $id)
                ->where('user_id', $record->requester_id)->lockForUpdate()->first();

            if ($record->status !== 'approved' || ! $grant) {
                throw ValidationException::withMessages(['reason' => 'Only active purchase-order creation grants can be revoked.']);
            }

            DB::table('permission_grants')->where('id', $grant->id)->update([
                'revoked_by' => auth()->id(), 'revoked_at' => $revokedAt, 'revocation_reason' => $data['reason'],
            ]);
            Inventory::audit('permission_grant_revoked', 'permission_requests', $id, [
                'grant_id' => $grant->id, 'user_id' => $grant->user_id, 'permission' => $grant->permission,
                'reason' => $data['reason'], 'revoked_at' => $revokedAt->toDateTimeString(),
            ]);
        }, 3);

        return back()->with('status', 'Purchase-order creation access revoked.');
    }
}
