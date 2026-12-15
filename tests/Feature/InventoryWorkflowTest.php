<?php

namespace Tests\Feature;

use App\Inventory;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InventoryWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private int $supplier;
    private int $tracked;
    private int $nonExpiring;

    protected function setUp(): void
    {
        parent::setUp();
        $category = DB::table('categories')->insertGetId(['name' => 'Supplies', 'category_code' => 'SUP']);
        $this->supplier = DB::table('suppliers')->insertGetId(['name' => 'Test Supplier']);
        foreach (['tracked' => true, 'nonExpiring' => false] as $key => $tracked) {
            $this->{$key} = DB::table('items')->insertGetId([
                'category_id' => $category, 'code' => $key, 'name' => $key,
                'unit' => 'box', 'expiry_tracked' => $tracked, 'reorder_level' => 10,
            ]);
        }
    }

    public function test_blank_skus_use_stored_category_codes_and_a_unique_sequence(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $ppe = DB::table('categories')->insertGetId(['name' => 'Renamed protective supplies', 'category_code' => 'PPE']);
        $mc = DB::table('categories')->insertGetId(['name' => 'Medical consumables', 'category_code' => 'MC']);
        $ce = DB::table('categories')->insertGetId(['name' => 'Clinical equipment', 'category_code' => 'CE']);
        $attributes = [
            'unit' => 'box', 'reorder_level' => 10, 'expiry_tracked' => '1', 'active' => '1',
        ];
        $this->post('/catalog/items', $attributes + [
            'name' => 'Reserved manual SKU', 'category_id' => $ppe, 'code' => 'DMC-PPE-000001',
        ])->assertRedirect('/catalog/items');
        DB::table('items')->where('id', $this->nonExpiring)->delete();
        foreach ([
            ['Medical Boots', $ppe, 'DMC-PPE-000002'],
            ['Paracetamol', $mc, 'DMC-MC-000003'],
            ['Clinical Scale', $ce, 'DMC-CE-000004'],
            ['Safety Goggles', $ppe, 'DMC-PPE-000005'],
        ] as [$name, $category, $expectedSku]) {
            $this->post('/catalog/items', $attributes + ['name' => $name, 'category_id' => $category, 'code' => '  '])
                ->assertSessionHasNoErrors()->assertRedirect('/catalog/items');
            $this->assertDatabaseHas('items', ['name' => $name, 'code' => $expectedSku]);
        }
        $bootsId = DB::table('items')->where('name', 'Medical Boots')->sole()->id;
        $this->post('/catalog/items/'.$bootsId, $attributes + ['name' => 'Medical Boots', 'category_id' => $mc])
            ->assertSessionHasNoErrors()->assertRedirect('/catalog/items');
        $this->assertDatabaseHas('items', ['id' => $bootsId, 'category_id' => $mc, 'code' => 'DMC-PPE-000002']);
    }

    public function test_manual_skus_are_unique_and_do_not_change_on_edit_or_category_move(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $category = DB::table('categories')->sole()->id;
        $destination = DB::table('categories')->insertGetId(['name' => 'Personal protective equipment', 'category_code' => 'PPE']);
        $attributes = [
            'unit' => 'box', 'reorder_level' => 10, 'expiry_tracked' => '1', 'active' => '1',
        ];
        $customCode = 'INTERNAL-001';
        $this->post('/catalog/items', $attributes + ['name' => 'Custom SKU', 'category_id' => $category, 'code' => $customCode])
            ->assertSessionHasNoErrors()->assertRedirect('/catalog/items');
        $this->post('/catalog/items', $attributes + ['name' => 'Same SKU', 'category_id' => $destination, 'code' => $customCode])
            ->assertSessionHasErrors('code');
        $item = DB::table('items')->where('code', $customCode)->sole();
        $this->get('/catalog/items/edit/'.$item->id)->assertOk()
            ->assertSee('value="'.$item->code.'" readonly', false);
        $this->post('/catalog/items/'.$item->id, $attributes + [
            'name' => 'Moved item', 'category_id' => $destination, 'code' => 'ATTEMPTED-REPLACEMENT',
        ])->assertRedirect('/catalog/items');
        $this->assertDatabaseHas('items', ['id' => $item->id, 'category_id' => $destination, 'name' => 'Moved item', 'code' => $customCode]);
        $this->assertDatabaseMissing('items', ['name' => 'Same SKU']);

        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('items')->insert([
            'name' => 'Direct duplicate', 'category_id' => $category, 'code' => $customCode,
            'unit' => 'box', 'expiry_tracked' => true,
        ]);
    }

    public function test_category_codes_are_explicit_unique_and_fixed_after_creation(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->post('/catalog/categories', ['name' => 'Protective gear', 'active' => '1'])
            ->assertSessionHasErrors('category_code');
        $this->post('/catalog/categories', ['name' => 'Protective gear', 'active' => '1', 'category_code' => 'PPE'])
            ->assertSessionHasNoErrors()->assertRedirect('/catalog/categories');
        $this->post('/catalog/categories', ['name' => 'Other gear', 'active' => '1', 'category_code' => 'PPE'])
            ->assertSessionHasErrors('category_code');
        $category = DB::table('categories')->where('category_code', 'PPE')->sole();
        $this->post('/catalog/categories/'.$category->id, ['name' => 'Renamed gear', 'active' => '1', 'category_code' => 'OTHER'])
            ->assertRedirect('/catalog/categories');
        $this->assertDatabaseHas('categories', ['id' => $category->id, 'name' => 'Renamed gear', 'category_code' => 'PPE']);
    }

    public function test_fefo_fifo_and_weighted_average_use_posted_batch_allocations(): void
    {
        $this->actingAs(User::factory()->create());
        $this->get('/stock/in')->assertOk()
            ->assertSee('data-confirm="Post this receipt and add the received quantities to inventory?"', false);
        $this->get('/stock/out')->assertOk()
            ->assertSee('data-confirm="Post this issue and deduct the issued quantities from inventory?"', false);
        $earlyExpiry = now('Asia/Manila')->addDays(20)->toDateString();
        $lateExpiry = now('Asia/Manila')->addDays(70)->toDateString();
        $older = now('Asia/Manila')->subDay()->toDateString();
        $today = Inventory::today();

        $this->receive('LATE', $this->tracked, 10, '20', $lateExpiry, $older);
        $this->receive('QUARANTINED', $this->tracked, 10, '35', now('Asia/Manila')->addDays(2)->toDateString(), $older);
        DB::table('stock_batches')->where('lot', 'QUARANTINED')->update(['quarantined' => true]);
        $this->receive('FIRST-TIE', $this->tracked, 10, '30', $earlyExpiry, $older);
        $this->receive('SECOND-TIE', $this->tracked, 10, '40', $earlyExpiry, $today);
        $this->receive('EXPIRED', $this->tracked, 10, '50', $today, $older);
        $this->receive('NEWER-FIFO', $this->nonExpiring, 8, '15', null, $today);
        $this->receive('OLDER-FIFO', $this->nonExpiring, 8, '10', null, $older);

        $issue = [
            'posted_on' => $today, 'requester' => 'Ward', 'lines' => [
                ['item_id' => $this->tracked, 'quantity' => 12],
                ['item_id' => $this->nonExpiring, 'quantity' => 9],
            ],
        ];
        $this->post('/stock/out', $issue)->assertRedirect();
        $out = DB::table('inventory_transactions')->where('type', 'out')->first();
        $allocations = DB::table('transaction_lines as l')->join('stock_batches as b', 'b.id', '=', 'l.stock_batch_id')
            ->where('l.inventory_transaction_id', $out->id)->orderBy('l.id')->get();

        $this->assertSame(['FIRST-TIE', 'SECOND-TIE', 'OLDER-FIFO', 'NEWER-FIFO'], $allocations->pluck('lot')->all());
        $this->assertSame([-10, -2, -8, -1], $allocations->pluck('quantity')->all());
        $this->assertEquals([35, 35, 12.5, 12.5], $allocations->pluck('unit_cost')->all());
        $this->get('/transactions/'.$out->id)->assertOk()->assertSee('FIRST-TIE');

        $issue['lines'][0]['quantity'] = 19;
        $this->post('/stock/out', $issue)->assertSessionHasErrors('lines');
        $this->assertDatabaseCount('inventory_transactions', 8);
        $this->assertDatabaseHas('stock_batches', ['lot' => 'QUARANTINED', 'remaining' => 10]);
        $this->assertDatabaseHas('stock_batches', ['lot' => 'LATE', 'remaining' => 10]);
    }

    public function test_stock_out_is_an_internal_issue_valued_at_the_existing_weighted_average(): void
    {
        $staff = User::factory()->create();
        $this->actingAs($staff);
        $today = Inventory::today();
        $this->receive('FIRST', $this->nonExpiring, 2, '10', null, $today);
        $this->receive('SECOND', $this->nonExpiring, 4, '25', null, $today);
        $this->get('/stock/out')->assertOk()
            ->assertSee('Issue stock for internal use by a person or department.')
            ->assertDontSee('Unit cost (PHP)');

        $this->post('/stock/out', [
            'posted_on' => $today, 'requester' => 'Ward', 'supplier_id' => $this->supplier,
            'tax' => '100', 'payment_total' => '999',
            'lines' => [['item_id' => $this->nonExpiring, 'quantity' => 1, 'unit_cost' => '999', 'selling_price' => '999']],
        ])->assertSessionHasNoErrors()->assertRedirect();
        $issue = DB::table('inventory_transactions')->where('type', 'out')->sole();
        $this->assertDatabaseHas('inventory_transactions', [
            'id' => $issue->id, 'actor_id' => $staff->id, 'requester' => 'Ward', 'supplier_id' => null, 'purchase_order_id' => null,
        ]);
        $this->assertDatabaseHas('transaction_lines', ['inventory_transaction_id' => $issue->id, 'quantity' => -1, 'unit_cost' => 20]);
        $this->assertDatabaseHas('items', ['id' => $this->nonExpiring, 'average_cost' => 20]);
        $this->assertDatabaseHas('activity_logs', ['actor_id' => $staff->id, 'action' => 'stock_out', 'subject_id' => $issue->id]);
        $this->get('/transactions/'.$issue->id)->assertOk()->assertSee('Internal stock issue')->assertSee('₱20.00')->assertSee('Ward');
        $this->get('/reports/stock')->assertOk()->assertSee('PHP')->assertViewHas('total', fn ($total) => (float) $total === 100.0);
    }

    public function test_expiry_date_rules_and_cleanup_are_enforced_server_side(): void
    {
        $staff = User::factory()->create();
        $admin = User::factory()->create();
        $admin->forceFill(['role' => 'admin'])->save();
        $this->actingAs($staff)->get('/expiry/cleanup')->assertForbidden();
        $this->post('/users', [])->assertForbidden();
        $this->post('/orders', [])->assertForbidden();

        $this->receive('MISSING-EXPIRY', $this->tracked, 2, '10', null, Inventory::today(), false);
        $this->receive('UNEXPECTED-EXPIRY', $this->nonExpiring, 2, '10', Inventory::today(), Inventory::today(), false);
        $this->assertDatabaseCount('inventory_transactions', 0);

        $this->receive('EXPIRED', $this->tracked, 2, '10', Inventory::today(), Inventory::today());
        $this->receive('UNDATED', $this->nonExpiring, 2, '10', null, Inventory::today());
        $this->actingAs($admin)->get('/reports/expiry')->assertOk()->assertSee('EXPIRED')->assertDontSee('UNDATED');
        $this->actingAs($admin)->get('/expiry/cleanup')->assertOk()->assertSee('EXPIRED')->assertDontSee('UNDATED')
            ->assertSee('data-confirm="Quarantine the expired batches listed in this preview?"', false);
        $this->assertDatabaseHas('stock_batches', ['lot' => 'EXPIRED', 'quarantined' => false]);
        $this->post('/expiry/cleanup', ['confirm' => '1', 'preview' => session('expiry_preview.token')])
            ->assertRedirect('/reports/expiry');
        $this->assertDatabaseHas('stock_batches', ['lot' => 'EXPIRED', 'quarantined' => true, 'remaining' => 2]);
        $this->assertDatabaseHas('stock_batches', ['lot' => 'UNDATED', 'quarantined' => false]);
        $this->assertDatabaseHas('activity_logs', ['action' => 'expiry_cleanup']);
    }

    public function test_purchase_order_changes_stock_only_when_received_and_can_be_reversed(): void
    {
        $admin = User::factory()->create();
        $admin->forceFill(['role' => 'admin'])->save();
        $created = $this->actingAs($admin)->post('/orders', [
            'supplier_id' => $this->supplier, 'lines' => [['item_id' => $this->nonExpiring, 'quantity' => 6]],
        ]);
        $orderId = DB::table('purchase_orders')->sole()->id;
        $created->assertRedirect('/orders/'.$orderId);
        $this->get('/orders/'.$orderId)->assertOk()
            ->assertSee('Document signatures')->assertSeeInOrder(['Prepared by','Checked by','Approved by'])
            ->assertSee('data-confirm="Mark this purchase order as ordered?"', false)
            ->assertSee('data-confirm="Cancel the outstanding purchase order quantities?"', false);
        $this->post('/orders/'.$orderId.'/status', ['status' => 'ordered'])->assertRedirect();
        $this->assertEquals(0, Inventory::stock()->where('i.id', $this->nonExpiring)->first()->on_hand);
        $this->assertEquals(6, Inventory::stock()->where('i.id', $this->nonExpiring)->first()->on_order);
        $this->get('/orders/'.$orderId.'/receive')->assertOk()
            ->assertSee('data-confirm="Post this receipt and add the received quantities to inventory?"', false);
        $receipt = $this->post('/orders/'.$orderId.'/receive', [
            'posted_on' => Inventory::today(), 'notes' => 'Partial delivery',
            'lines' => [['item_id' => $this->nonExpiring, 'quantity' => 2, 'unit_cost' => '25.00', 'lot' => 'PO-LOT']],
        ]);
        $receiptId = DB::table('inventory_transactions')->sole()->id;
        $receipt->assertRedirect('/transactions/'.$receiptId);
        $this->assertDatabaseHas('purchase_orders', ['status' => 'partial']);
        $this->assertEquals(2, Inventory::stock()->where('i.id', $this->nonExpiring)->first()->on_hand);
        $this->get('/transactions/'.$receiptId)->assertOk()
            ->assertSee('Document signatures')->assertSeeInOrder(['Prepared by','Checked by','Approved by'])
            ->assertSee('data-confirm="Archive this transaction?"', false)
            ->assertSee('data-confirm="Post a compensating stock movement?"', false);
        $this->post('/transactions/'.$receiptId.'/archive', ['archived' => '1'])->assertSessionHas('status', 'Archive status saved.');
        $this->get('/transactions/'.$receiptId)->assertOk()
            ->assertSee('data-confirm="Restore this transaction from the archive?"', false);
        $this->post('/transactions/'.$receiptId.'/archive', ['archived' => '0'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('inventory_transactions', ['id' => $receiptId, 'archived_at' => null]);
        $this->assertDatabaseHas('activity_logs', ['action' => 'archived', 'subject_id' => $receiptId]);
        $this->assertDatabaseHas('activity_logs', ['action' => 'restored', 'subject_id' => $receiptId]);
        $response = $this->post('/transactions/'.$receiptId.'/reverse', ['reason' => 'Incorrect delivery']);
        $reversalId = DB::table('inventory_transactions')->where('reverses_id', $receiptId)->sole()->id;
        $response->assertRedirect('/transactions/'.$reversalId);
        $this->assertDatabaseHas('purchase_orders', ['status' => 'ordered']);
        $this->assertDatabaseHas('inventory_transactions', ['id' => $reversalId, 'reverses_id' => $receiptId]);
        $this->assertEquals(0, Inventory::stock()->where('i.id', $this->nonExpiring)->first()->on_hand);
        $this->post('/orders/'.$orderId.'/status', ['status' => 'cancelled', 'reason' => 'Cancelled by supplier.'])
            ->assertSessionHas('status', 'Purchase order updated.');
        $this->assertDatabaseHas('purchase_orders', ['id' => $orderId, 'status' => 'cancelled']);
        $this->assertDatabaseHas('activity_logs', ['action' => 'order_status_changed', 'subject_id' => $orderId]);
    }

    private function receive(string $lot, int $item, int $qty, string $cost, ?string $expiry, string $date, bool $valid = true): void
    {
        $response = $this->post('/stock/in', [
            'posted_on' => $date, 'supplier_id' => $this->supplier, 'lines' => [[
                'item_id' => $item, 'quantity' => $qty, 'unit_cost' => $cost, 'lot' => $lot, 'expiry_date' => $expiry,
            ]],
        ]);
        if ($valid) {
            $response->assertSessionHasNoErrors()->assertRedirect();
        } else {
            $response->assertSessionHasErrors('lines.0.expiry_date');
        }
    }
}
