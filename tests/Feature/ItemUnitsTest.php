<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ItemUnitsTest extends TestCase
{
    use RefreshDatabase;

    private int $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['role'=>'admin']));
        $this->category = DB::table('categories')->insertGetId(['name'=>'Medical','category_code'=>'MC']);
    }

    private function data(string $unit = 'box'): array
    {
        return ['name'=>'Gauze','category_id'=>$this->category,'unit'=>$unit,
            'active'=>'1','expiry_tracked'=>'0','batch_tracked'=>'0','reorder_level'=>'5'];
    }

    private function item(string $unit = 'box'): int
    {
        return DB::table('items')->insertGetId($this->data($unit) + ['code'=>'UNIT-'.uniqid()]);
    }

    public function test_configured_select_issue_order_labels_and_all_units_save_as_text(): void
    {
        $units = ['piece'=>'Piece','box'=>'Box','set'=>'Set','kit'=>'Kit','pack'=>'Pack','pair'=>'Pair','bottle'=>'Bottle','roll'=>'Roll'];
        $this->assertSame($units,config('units'));
        $page = $this->get('/catalog/items/edit')->assertOk()->assertSee('Select unit')
            ->assertSee('data-item-unit',false)->assertSee('Issue order')->assertSee('Select issue order')
            ->assertSee('Expiry-tracked (FEFO: earliest expiry first)')->assertSee('Non-expiring (FIFO: oldest received first)')
            ->assertDontSee('Select an allocation rule');
        $this->assertMatchesRegularExpression('/<select[^>]*name="unit"[^>]*required/s',$page->getContent());
        foreach ($units as $unit=>$label) {
            $page->assertSee('value="'.$unit.'"',false);
            $this->post('/catalog/items',$this->data($unit))->assertSessionHasNoErrors()->assertRedirect('/catalog/items');
            $this->assertDatabaseHas('items',['unit'=>$unit]);
        }
        $this->get('/catalog/items/edit/'.DB::table('items')->first()->id)->assertOk()->assertSee('Counted in pieces');
        $file = tmpfile();
        try {
            fwrite($file,$this->get('/catalog/items?export=xlsx')->assertOk()->streamedContent());
            $book = \PhpOffice\PhpSpreadsheet\IOFactory::load(stream_get_meta_data($file)['uri']);
            $this->assertSame(\PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING,$book->getActiveSheet()->getCell('D8')->getDataType());
            $this->assertContains($book->getActiveSheet()->getCell('D8')->getValue(),array_keys($units));
            $book->disconnectWorksheets();
        } finally { fclose($file); }
    }

    public function test_invalid_unit_is_rejected_and_old_input_survives_validation_errors(): void
    {
        $this->from('/catalog/items/edit')->post('/catalog/items',$this->data('crate'))
            ->assertSessionHasErrors(['unit'=>'Choose a unit from the list.']);
        $this->assertDatabaseCount('items',0);
        $this->from('/catalog/items/edit')->post('/catalog/items',array_replace($this->data('pair'),['name'=>'']))
            ->assertSessionHasErrors('name');
        $page = $this->get('/catalog/items/edit')->assertOk()->assertSee('Counted in pairs');
        $this->assertMatchesRegularExpression('/<option value="pair"[^>]*selected/',$page->getContent());
    }

    public function test_legacy_units_are_preserved_including_long_blank_and_whitespace_values(): void
    {
        $supplier = DB::table('suppliers')->insertGetId(['name'=>'Legacy supplier']);
        foreach (['bxo',str_repeat('old-unit',12),'',' box '] as $unit) {
            $id = $this->item($unit);
            $page = $this->get('/catalog/items/edit/'.$id)->assertOk()->assertSee('(current)');
            $token = \App\ItemUnits::formValue($unit);
            $this->post('/catalog/items/'.$id,array_replace($this->data($token),['name'=>'Renamed']))
                ->assertSessionHasNoErrors()->assertRedirect('/catalog/items');
            $this->assertTrue(DB::table('items')->where('id',$id)->value('unit') === $unit);
            DB::table('stock_batches')->insert(['item_id'=>$id,'supplier_id'=>$supplier,
                'received_on'=>'2026-12-01','receipt_cost'=>1,'remaining'=>0]);
            $this->get('/catalog/items/edit/'.$id)->assertOk()->assertSee('(current)')->assertSee('Locked because this item has stock history');
            $this->post('/catalog/items/'.$id,$this->data($token))->assertSessionHasNoErrors();
            $this->post('/catalog/items/'.$id,$this->data('piece'))->assertSessionHasErrors('unit');
            $this->assertTrue(DB::table('items')->where('id',$id)->value('unit') === $unit);
        }
    }

    public function test_each_history_source_locks_units_and_crafted_changes_are_rejected(): void
    {
        $supplier = DB::table('suppliers')->insertGetId(['name'=>'Supplier']);
        foreach (['batch','movement','order','adjustment'] as $history) {
            $id = $this->item();
            if ($history === 'batch') {
                DB::table('stock_batches')->insert(['item_id'=>$id,'supplier_id'=>$supplier,'received_on'=>'2026-12-01','receipt_cost'=>1,'remaining'=>0]);
            } elseif ($history === 'order') {
                $order = DB::table('purchase_orders')->insertGetId(['supplier_id'=>$supplier,'actor_id'=>auth()->id(),'status'=>'cancelled','reference'=>'ORDER-UNIT']);
                DB::table('purchase_order_lines')->insert(['purchase_order_id'=>$order,'item_id'=>$id,'ordered'=>1,'received'=>0]);
            } else {
                $batch = DB::table('stock_batches')->insertGetId(['item_id'=>$id,'supplier_id'=>$supplier,'received_on'=>'2026-12-01','receipt_cost'=>1,'remaining'=>0]);
                $transaction = DB::table('inventory_transactions')->insertGetId(['actor_id'=>auth()->id(),
                    'type'=>$history === 'adjustment' ? 'adjustment' : 'out','posted_on'=>'2026-12-01','reference'=>'UNIT-'.$history]);
                DB::table('transaction_lines')->insert(['inventory_transaction_id'=>$transaction,'item_id'=>$id,'stock_batch_id'=>$batch,'quantity'=>-1,'unit_cost'=>1]);
            }
            $page = $this->get('/catalog/items/edit/'.$id)->assertOk()->assertSee('Locked because this item has stock history');
            $this->assertMatchesRegularExpression('/<select[^>]*name="unit"[^>]*disabled/s',$page->getContent());
            $this->post('/catalog/items/'.$id,$this->data('piece'))->assertSessionHasErrors('unit');
            $this->assertDatabaseHas('items',['id'=>$id,'unit'=>'box']);
            $this->post('/catalog/items/'.$id,array_replace($this->data(),['name'=>'Safe rename']))->assertSessionHasNoErrors();
            $this->assertDatabaseHas('items',['id'=>$id,'unit'=>'box','name'=>'Safe rename']);
        }
    }

    public function test_unused_item_unit_can_change_and_rendering_does_not_change_any_item(): void
    {
        $id = $this->item();
        $before = DB::table('items')->get()->toJson();
        $this->get('/catalog/items/edit/'.$id)->assertOk()->assertDontSee('Locked because this item has stock history');
        $this->assertTrue($before === DB::table('items')->get()->toJson());
        $this->post('/catalog/items/'.$id,$this->data('kit'))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('items',['id'=>$id,'unit'=>'kit']);
        $this->actingAs(User::factory()->create(['role'=>'staff']))->get('/catalog/items/edit/'.$id)->assertForbidden();
        $this->post('/catalog/items/'.$id,$this->data('box'))->assertForbidden();
    }
}
