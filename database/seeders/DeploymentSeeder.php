<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\{DB, Hash};
use RuntimeException;

class DeploymentSeeder extends Seeder
{
    private const DATA_TABLES = ['users','categories','suppliers','items','purchase_orders','purchase_order_lines',
        'stock_batches','inventory_transactions','transaction_lines','permission_requests','permission_grants',
        'activity_logs','inventory_settings'];

    public function run(): void
    {
        if (!app()->environment('production','testing')) throw new RuntimeException('Use the local DemoSeeder for XAMPP.');
        DB::transaction(function () {
            // Migrations initialize this singleton. It serializes simultaneous first-start attempts.
            if (!DB::table('item_sku_sequences')->where('id',1)->lockForUpdate()->first()) {
                throw new RuntimeException('Complete forward migrations before deployment seeding.');
            }
            foreach (self::DATA_TABLES as $table) if (DB::table($table)->exists()) return;
            $passwords = [config('deployment.admin_password'),config('deployment.staff_password')];
            foreach ($passwords as $password) {
                if (!is_string($password) || strlen($password)<12 || strlen($password)>72) {
                    throw new RuntimeException('Both deployment passwords must be supplied through environment variables and contain 12 to 72 bytes.');
                }
            }
            User::unguarded(function () use ($passwords) {
                foreach ([['admin','Administrator','admin',$passwords[0]],['staff','Inventory Staff','staff',$passwords[1]]] as [$username,$name,$role,$password]) {
                    User::create(['username'=>$username,'name'=>$name,'email'=>$username.'@example.test',
                        'role'=>$role,'active'=>true,'password'=>Hash::make($password)]);
                }
            });
        },3);
    }
}
