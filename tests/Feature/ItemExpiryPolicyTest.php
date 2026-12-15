<?php

namespace Tests\Feature;

use App\Inventory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ItemExpiryPolicyTest extends TestCase
{
    use RefreshDatabase;

    private int $equipment;
    private int $supplies;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->equipment = DB::table('categories')->insertGetId(['name' => 'Clinical Equipment', 'category_code' => 'CE']);
        $this->supplies = DB::table('categories')->insertGetId(['name' => 'Medical Supplies', 'category_code' => 'MC']);
    }

    public function test_clinical_equipment_defaults_to_fifo_and_an_admin_can_override_it_per_item(): void
    {
        $this->get('/catalog/items/edit')->assertOk()
            ->assertSee('data-expiry-default="0"', false)
            ->assertSee('Non-expiring (FIFO: oldest received first)')
            ->assertSee('Expiry-tracked (FEFO: earliest expiry first)');
        $equipment = $this->item($this->equipment, 'EQUIPMENT');
        $this->post('/catalog/items', $equipment)->assertSessionHasNoErrors()->assertRedirect('/catalog/items');
        $this->assertDatabaseHas('items', ['code' => 'EQUIPMENT', 'expiry_tracked' => false]);

        $this->post('/catalog/items', $this->item($this->equipment, 'EQUIPMENT-DATED') + ['expiry_tracked' => '1'])
            ->assertSessionHasNoErrors()->assertRedirect('/catalog/items');
        $this->assertDatabaseHas('items', ['code' => 'EQUIPMENT-DATED', 'expiry_tracked' => true]);
        $this->get('/catalog/items')->assertOk()->assertSee('Non-expiring / FIFO')->assertSee('Expiry-tracked / FEFO');

        $id = DB::table('items')->where('code', 'EQUIPMENT')->sole()->id;
        $this->post('/catalog/items/'.$id, $equipment + ['expiry_tracked' => '1'])
            ->assertSessionHasNoErrors()->assertRedirect('/catalog/items');
        $this->assertDatabaseHas('items', ['id' => $id, 'code' => 'EQUIPMENT', 'expiry_tracked' => true]);
        $this->actingAs(User::factory()->create())->post('/catalog/items/'.$id, $equipment + ['expiry_tracked' => '0'])
            ->assertForbidden();
    }

    public function test_other_categories_allow_either_setting_and_moving_items_preserves_the_explicit_setting(): void
    {
        $fifo = $this->item($this->supplies, 'SUPPLIES-FIFO');
        $this->post('/catalog/items', $fifo)->assertSessionHasErrors('expiry_tracked');
        $this->post('/catalog/items', $fifo + ['expiry_tracked' => '0'])
            ->assertSessionHasNoErrors()->assertRedirect('/catalog/items');
        $this->post('/catalog/items', $this->item($this->supplies, 'SUPPLIES-FEFO') + ['expiry_tracked' => '1'])
            ->assertSessionHasNoErrors()->assertRedirect('/catalog/items');
        $dated = DB::table('items')->where('code', 'SUPPLIES-FEFO')->sole();
        $this->post('/catalog/items/'.$dated->id, $this->item($this->equipment, 'SUPPLIES-FEFO') + ['expiry_tracked' => '1'])
            ->assertSessionHasNoErrors()->assertRedirect('/catalog/items');
        $this->assertDatabaseHas('items', ['id' => $dated->id, 'code' => 'SUPPLIES-FEFO', 'category_id' => $this->equipment, 'expiry_tracked' => true]);
        $this->assertDatabaseHas('items', ['code' => 'SUPPLIES-FIFO', 'expiry_tracked' => false]);
    }

    public function test_tracking_can_change_after_stock_is_depleted_without_reclassifying_historical_batches(): void
    {
        $data = $this->item($this->equipment, 'EQUIPMENT');
        $this->post('/catalog/items', $data + ['expiry_tracked' => '0'])->assertSessionHasNoErrors();
        $item = DB::table('items')->sole();
        $supplier = DB::table('suppliers')->insertGetId(['name' => 'Supplier']);
        $this->post('/stock/in', [
            'supplier_id' => $supplier, 'posted_on' => Inventory::today(),
            'lines' => [['item_id' => $item->id, 'quantity' => 2, 'unit_cost' => '20']],
        ])->assertSessionHasNoErrors()->assertRedirect();
        $batch = DB::table('stock_batches')->sole();

        $this->post('/catalog/items/'.$item->id, $data + ['expiry_tracked' => '1'])
            ->assertSessionHasErrors('expiry_tracked');
        $this->post('/stock/out', [
            'posted_on' => Inventory::today(), 'requester' => 'Ward',
            'lines' => [['item_id' => $item->id, 'quantity' => 2]],
        ])->assertSessionHasNoErrors()->assertRedirect();
        $issue = DB::table('inventory_transactions')->where('type', 'out')->sole();
        $this->post('/catalog/items/'.$item->id, $data + ['expiry_tracked' => '1'])
            ->assertSessionHasNoErrors()->assertRedirect('/catalog/items');
        $this->assertDatabaseHas('items', ['id' => $item->id, 'code' => 'EQUIPMENT', 'expiry_tracked' => true]);

        $this->post('/transactions/'.$issue->id.'/reverse', ['reason' => 'Test historical reversal'])
            ->assertSessionHasErrors('lines');
        $this->post('/adjustments', ['batch_id' => $batch->id, 'direction' => 'increase', 'quantity' => 1, 'reason' => 'physical_count', 'notes' => 'Test historical increase'])
            ->assertSessionHasErrors('lines');
        $this->assertDatabaseHas('stock_batches', ['id' => $batch->id, 'lot' => null, 'expiry_date' => null, 'remaining' => 0]);
        $this->assertDatabaseCount('inventory_transactions', 2);
    }

    private function item(int $category, string $code): array
    {
        return [
            'name' => $code, 'code' => $code, 'category_id' => $category, 'active' => '1',
            'unit' => 'piece', 'reorder_level' => 0, 'batch_tracked' => '0',
        ];
    }
}
