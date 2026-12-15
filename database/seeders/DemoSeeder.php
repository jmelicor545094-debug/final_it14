<?php

namespace Database\Seeders;

use App\Inventory;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\{Auth, DB, Hash};

class DemoSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new \RuntimeException('Demo accounts are available only in local or testing environments.');
        }
        DB::transaction(function () {
            if (DB::table('users')->whereIn('username', ['demo-admin', 'demo-staff'])->exists()) {
                throw new \RuntimeException('Existing demo accounts must be renamed with medcare:set-demo-logins; no seed data was changed.');
            }
            $definitions = [
                'admin' => ['name'=>'Demo Administrator','email'=>'admin@example.test','role'=>'admin'],
                'staff' => ['name'=>'Demo Inventory Staff','email'=>'staff@example.test','role'=>'staff'],
            ];
            $existing = DB::table('users')->lockForUpdate()->get(['username','name','email','role']);
            foreach ($existing as $user) {
                $expected = $definitions[$user->username] ?? null;
                if ($expected === null || $user->name !== $expected['name']
                    || $user->email !== $expected['email'] || $user->role !== $expected['role']) {
                    throw new \RuntimeException('The demo seeder refuses to change existing non-demo accounts.');
                }
            }
            $hasInventory = DB::table('items')->exists() || DB::table('categories')->exists()
                || DB::table('suppliers')->exists() || DB::table('inventory_transactions')->exists();
            if ($hasInventory) {
                if ($existing->count() === 2) return;
                throw new \RuntimeException('Use the demo seeder on an empty inventory.');
            }

            $accounts = User::unguarded(function () use ($definitions) {
                return [
                    'admin' => User::updateOrCreate(['username'=>'admin'],
                        $definitions['admin'] + ['password'=>Hash::make('admin')]),
                    'staff' => User::updateOrCreate(['username'=>'staff'],
                        $definitions['staff'] + ['password'=>Hash::make('staff')]),
                ];
            });
            $admin = $accounts['admin']->id;
            $stamp = ['created_at' => now(), 'updated_at' => now()];
            foreach (['Medical consumables' => 'MC', 'Personal protective equipment' => 'PPE', 'Clinical equipment' => 'CE'] as $name => $code) {
                $categories[$name] = DB::table('categories')->insertGetId($stamp + ['name' => $name, 'category_code' => $code]);
            }
            $supplier = DB::table('suppliers')->insertGetId($stamp + [
                'name' => 'Sample Health Supply', 'contact_person' => 'Demo Contact',
                'email' => 'supply@example.test', 'delivery_schedule' => 'Monday and Thursday',
            ]);

            $products = [
                ['MD-101', 'Sterile gauze pads', 'Medical consumables', 'box', 18, true, 45, '175.00', 65],
                ['MD-102', 'Wound dressing kits', 'Medical consumables', 'kit', 15, true, 8, '245.00', 45],
                ['PE-201', 'Nitrile examination gloves', 'Personal protective equipment', 'box', 30, true, 72, '320.00', 350],
                ['PE-202', 'Protective face shields', 'Personal protective equipment', 'piece', 10, false, 27, '85.00', null],
                ['CE-301', 'Digital thermometers', 'Clinical equipment', 'piece', 15, false, 8, '480.00', null],
                ['CE-302', 'Manual blood pressure cuffs', 'Clinical equipment', 'set', 4, false, 13, '1190.00', null],
            ];
            foreach ($products as [$code, $name, $category, $unit, $reorder, $tracked, $quantity, $cost, $days]) {
                $items[$code] = DB::table('items')->insertGetId($stamp + [
                    'code' => $code, 'name' => $name, 'category_id' => $categories[$category],
                    'unit' => $unit, 'reorder_level' => $reorder, 'expiry_tracked' => $tracked,
                ]);
            }

            Auth::onceUsingId($admin);
            $inventory = app(Inventory::class);
            foreach ($products as $offset => [$code, , , , , , $quantity, $cost, $days]) {
                $inventory->post('in', [
                    'supplier_id' => $supplier, 'posted_on' => now('Asia/Manila')->subDays(6 - $offset)->toDateString(),
                    'notes' => 'Sample opening receipt', 'lines' => [[
                        'item_id' => $items[$code], 'quantity' => $quantity, 'unit_cost' => $cost,
                        'lot' => 'DEMO-'.$code, 'expiry_date' => $days === null ? null : now('Asia/Manila')->addDays($days)->toDateString(),
                    ]],
                ]);
            }
            $inventory->post('in', [
                'supplier_id' => $supplier, 'posted_on' => now('Asia/Manila')->subDays(7)->toDateString(),
                'notes' => 'Demo expired batch for cleanup preview', 'lines' => [[
                    'item_id' => $items['MD-101'], 'quantity' => 4, 'unit_cost' => '169.00',
                    'lot' => 'DEMO-EXPIRED', 'expiry_date' => now('Asia/Manila')->subDays(2)->toDateString(),
                ]],
            ]);
            $inventory->post('out', [
                'requester' => 'Demo Treatment Room', 'posted_on' => Inventory::today(),
                'lines' => [['item_id' => $items['PE-201'], 'quantity' => 11], ['item_id' => $items['MD-101'], 'quantity' => 9]],
            ]);
        }, 3);
    }
}
