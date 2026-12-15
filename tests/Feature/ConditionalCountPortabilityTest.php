<?php

namespace Tests\Feature;

use App\{ActivityQuery, DashboardSeries, Inventory};
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ConditionalCountPortabilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_transaction_and_adjustment_counts_cover_empty_archived_and_reversal_records(): void
    {
        $admin = User::factory()->create(['role'=>'admin']);
        $staff = User::factory()->create(['role'=>'staff']);
        $this->actingAs($admin);
        foreach (['/transactions/history','/transactions/adjustment-history'] as $path) {
            $this->get($path)->assertOk()->assertViewHas('viewCounts',['active'=>0,'archived'=>0,'all'=>0]);
        }
        $original = null;
        foreach (['in','out','adjustment','reversal'] as $index=>$type) {
            $id = DB::table('inventory_transactions')->insertGetId(['actor_id'=>$admin->id,'type'=>$type,
                'reference'=>'COUNT-'.$index,'posted_on'=>Inventory::today(),
                'archived_at'=>in_array($index,[1,2],true) ? now() : null,
                'reverses_id'=>$type === 'reversal' ? $original : null]);
            if ($type === 'adjustment') $original = $id;
        }
        foreach ([$admin,$staff] as $user) {
            $this->actingAs($user);
            foreach (['active','archived','all'] as $view) {
                $this->get('/transactions/history?view='.$view)->assertOk()
                    ->assertViewHas('viewCounts',['active'=>2,'archived'=>2,'all'=>4]);
                $this->get('/transactions/adjustment-history?view='.$view)->assertOk()
                    ->assertViewHas('viewCounts',['active'=>1,'archived'=>1,'all'=>2]);
            }
            $this->get('/transactions/history?q=COUNT-0')->assertOk()
                ->assertViewHas('viewCounts',['active'=>1,'archived'=>0,'all'=>1]);
        }
    }

    public function test_inventory_dashboard_expiry_category_and_activity_conditional_counts(): void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-14 00:01:00','Asia/Manila'));
        $admin = User::factory()->create(['role'=>'admin']);
        $staff = User::factory()->create(['role'=>'staff']);
        $this->actingAs($admin);
        $empty = Inventory::figures();
        $this->assertEquals([0,0,0],[$empty->items,$empty->low,$empty->empty_count]);
        $this->assertSame(0,bccomp((string)$empty->value,'0',6));
        $category = DB::table('categories')->insertGetId(['name'=>'Count supplies','category_code'=>'COUNT']);
        $supplier = DB::table('suppliers')->insertGetId(['name'=>'Count supplier']);
        DB::table('inventory_settings')->insert(['id'=>1,'near_expiry_days'=>60]);
        $fifo = null;
        foreach ([0,10,45,100,null] as $index=>$days) {
            $id = DB::table('items')->insertGetId(['name'=>'Count item '.$index,'code'=>'COUNT-'.$index,
                'category_id'=>$category,'unit'=>'piece','active'=>true,'expiry_tracked'=>$days !== null,
                'reorder_level'=>3,'average_cost'=>'2.000000']);
            DB::table('stock_batches')->insert(['item_id'=>$id,'supplier_id'=>$supplier,'remaining'=>$index+1,
                'received_on'=>Inventory::today(),'expiry_date'=>$days === null ? null : now('Asia/Manila')->addDays($days)->toDateString(),
                'receipt_cost'=>'2.000000','quarantined'=>false]);
            if ($days === null) $fifo = $id;
        }
        DB::table('stock_batches')->insert(['item_id'=>$fifo,'supplier_id'=>$supplier,'remaining'=>1,
            'received_on'=>Inventory::today(),'expiry_date'=>null,'receipt_cost'=>'2.000000','quarantined'=>true]);
        DB::table('items')->insert(['name'=>'Inactive','code'=>'INACTIVE','category_id'=>$category,'unit'=>'piece','active'=>false,'expiry_tracked'=>false]);
        $figures = Inventory::figures();
        $this->assertEquals([5,2,1],[$figures->items,$figures->low,$figures->empty_count]);
        $this->assertSame(0,bccomp((string)$figures->value,'32.000000',6));
        $summary = $this->get('/catalog/items')->assertOk()->viewData('summary');
        $this->assertEquals([6,2,2],[$summary->total,$summary->low,$summary->empty_count]);
        $this->assertSame(0,bccomp((string)$summary->value,'32.000000',6));
        $this->get('/catalog/items?status=0')->assertOk()->assertViewHas('rows',fn ($r) => $r->total() === 1);
        $this->get('/catalog/items?status=1')->assertOk()->assertViewHas('rows',fn ($r) => $r->total() === 5);
        $dashboard = $this->get('/')->assertOk();
        $this->assertSame(5,$dashboard->viewData('items'));
        $this->assertSame(2,$dashboard->viewData('lowCount'));
        $this->assertSame([1,1,1,1],array_column($dashboard->viewData('expiryRisk'),'count'));
        $this->assertSame([1,2,3,4],array_column($dashboard->viewData('riskUnits'),'count'));
        $this->assertEquals(2,DashboardSeries::coverage()[0]->above);
        $this->assertEquals(5,$dashboard->viewData('categories')->first()->total);
        foreach ([[$staff,'login'],[$admin,'login'],[$admin,'excel_export']] as [$user,$action]) {
            DB::table('activity_logs')->insert(['actor_id'=>$user->id,'action'=>$action,'subject'=>'users','created_at'=>now()]);
        }
        $totals = ActivityQuery::todayTotals(ActivityQuery::scope($admin));
        $this->assertEquals([3,2,1],[$totals->today,$totals->signins,$totals->exports]);
        $totals = ActivityQuery::todayTotals(ActivityQuery::scope($staff));
        $this->assertEquals([1,1,0],[$totals->today,$totals->signins,$totals->exports]);
    }
}
