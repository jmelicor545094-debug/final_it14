<?php

namespace Tests\Feature;

use App\Inventory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ThousandsSeparatorFeatureTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_inventory_report_purchase_order_and_receipt_render_commas(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin);
        $category = DB::table('categories')->insertGetId(['name' => 'Capital supplies', 'category_code' => 'CS']);
        $supplier = DB::table('suppliers')->insertGetId(['name' => 'Capital Supplier']);
        $item = DB::table('items')->insertGetId([
            'name' => 'High-value monitor', 'code' => 'HV-9000', 'unit' => 'piece', 'category_id' => $category,
            'active' => true, 'expiry_tracked' => false, 'reorder_level' => 100, 'average_cost' => '881192.86',
        ]);
        DB::table('stock_batches')->insert([
            'item_id' => $item, 'supplier_id' => $supplier, 'lot' => 'HV-LOT', 'received_on' => Inventory::today(),
            'remaining' => 9000, 'receipt_cost' => '881192.86', 'quarantined' => false,
        ]);

        $this->get('/')->assertOk()->assertSee('₱7,930,735,740.00');
        $this->get('/catalog/items')->assertOk()->assertSee('9,000')->assertSee('₱881,192.86')->assertSee('₱7,930,735,740.00');
        $this->get('/reports/stock')->assertOk()->assertSee('9,000')->assertSee('₱881,192.86')->assertSee('₱7,930,735,740.00');

        $order = DB::table('purchase_orders')->insertGetId([
            'reference' => 'PO-SEPARATOR', 'supplier_id' => $supplier, 'actor_id' => $admin->id, 'status' => 'ordered',
        ]);
        DB::table('purchase_order_lines')->insert(['purchase_order_id' => $order, 'item_id' => $item, 'ordered' => 9000, 'received' => 0]);
        $this->get('/orders/'.$order)->assertOk()->assertSee('9,000');

        $transaction = DB::table('inventory_transactions')->insertGetId([
            'type' => 'in', 'reference' => 'IN-SEPARATOR', 'actor_id' => $admin->id, 'posted_on' => Inventory::today(), 'supplier_id' => $supplier,
        ]);
        $batch = DB::table('stock_batches')->where('item_id', $item)->value('id');
        DB::table('transaction_lines')->insert([
            'inventory_transaction_id' => $transaction, 'item_id' => $item, 'stock_batch_id' => $batch,
            'quantity' => 9000, 'unit_cost' => '881192.86',
        ]);
        $this->get('/transactions/'.$transaction)->assertOk()->assertSee('9,000')->assertSee('₱881,192.86');
    }

    public function test_quantity_and_cost_accept_plain_or_comma_separated_submissions(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin);
        $category = DB::table('categories')->insertGetId(['name' => 'Supplies', 'category_code' => 'SEP']);
        $supplier = DB::table('suppliers')->insertGetId(['name' => 'Separator Supplier']);
        $item = DB::table('items')->insertGetId([
            'name' => 'Separator item', 'code' => 'SEP-ITEM', 'unit' => 'piece', 'category_id' => $category,
            'active' => true, 'expiry_tracked' => false, 'reorder_level' => 10,
        ]);

        $payload = [
            'supplier_id' => $supplier, 'posted_on' => Inventory::today(), 'notes' => 'Comma test',
            'lines' => [['item_id' => $item, 'quantity' => '9,000', 'unit_cost' => '881,192.86', 'lot' => 'SEP-LOT', 'expiry_date' => null]],
        ];
        $this->post('/stock/in', $payload)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertDatabaseHas('stock_batches', ['item_id' => $item, 'remaining' => 9000, 'receipt_cost' => '881192.86']);

        $payload['lines'][0]['quantity'] = '9,00';
        $this->from('/stock/in')->post('/stock/in', $payload)->assertSessionHasErrors('lines.0.quantity');
    }
}
