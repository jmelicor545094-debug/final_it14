<?php

namespace Tests\Feature;

use App\Inventory;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Illuminate\Support\Facades\DB;

class MonthlyDashboardTest extends TestCase
{
    use RefreshDatabase;

    private function movement(User $actor, string $date, string $type, int $quantity): void
    {
        $category = DB::table('categories')->insertGetId(['name'=>'Group '.$date.$type,'category_code'=>'C'.DB::table('categories')->count()]);
        $item = DB::table('items')->insertGetId(['name'=>'Gauze','category_id'=>$category,'unit'=>'box',
            'code'=>'CODE-'.$category,'expiry_tracked'=>false]);
        $supplier = DB::table('suppliers')->insertGetId(['name'=>'Supply '.$category]);
        $batch = DB::table('stock_batches')->insertGetId(['item_id'=>$item,'supplier_id'=>$supplier,
            'received_on'=>$date,'remaining'=>0,'receipt_cost'=>1]);
        $id = DB::table('inventory_transactions')->insertGetId(['actor_id'=>$actor->id,'type'=>$type,
            'posted_on'=>$date,'reference'=>'REF-'.$category]);
        DB::table('transaction_lines')->insert(['inventory_transaction_id'=>$id,'item_id'=>$item,
            'stock_batch_id'=>$batch,'quantity'=>$type === 'out' ? -$quantity : $quantity,'unit_cost'=>1]);
    }

    public function test_one_monthly_table_and_remaining_cards_use_the_selected_range_for_both_roles(): void
    {
        $this->travelTo(now('Asia/Manila')->setDate(2026,6,10));
        $admin = User::factory()->create(['role'=>'admin']);
        $this->movement($admin,'2026-02-01','in',1200);
        $this->movement($admin,'2026-03-01','out',200);
        $this->movement($admin,'2025-02-01','in',900);
        foreach ([$admin,User::factory()->create(['role'=>'staff'])] as $user) {
            $page = $this->actingAs($user)->get('/?year=2026')->assertOk()->assertSee('Total in: 1,200')
                ->assertDontSee('Compare movements')->assertSee('Stock movements')->assertSee('Stock health')->assertSee('Inventory value by category')->assertSee('Expiry risk')
                ->assertViewHas('displayCount',6)->assertSee('aria-expanded="false"',false);
            $doc = new DOMDocument;
            @$doc->loadHTML($page->getContent());
            $xpath = new DOMXPath($doc);
            $this->assertSame(1,$xpath->query('//table[@aria-label="Monthly movements"]')->length);
            $this->assertSame(6,$xpath->query('//*[@id="monthly-movements-table"]//tbody/tr')->length);
            $this->assertSame($user->role === 'admin' ? 7 : 6, $xpath->query('//*[contains(concat(" ", @class, " "), " overview ")]/section')->length);
            $this->assertGreaterThan(0,$xpath->query('//*[@id="monthly-movements-table"]//span[@aria-label="No posted units"]')->length);
            $this->assertSame('1,200',$xpath->query('//*[@id="monthly-movements-table"]//tfoot/tr/td[1]')->item(0)->textContent);
            $this->assertSame('200',$xpath->query('//*[@id="monthly-movements-table"]//tfoot/tr/td[2]')->item(0)->textContent);
            $this->assertSame('1,000',$xpath->query('//*[@id="monthly-movements-table"]//tfoot/tr/td[3]')->item(0)->textContent);
            $this->get('/?year=2026&all_months=1')->assertOk()->assertViewHas('displayCount',12)
                ->assertSee('aria-expanded="true"',false)->assertSee('Show default months');
            $this->get('/?year=2025')->assertOk()->assertSee('Posted units - 2025')
                ->assertViewHas('monthlyTotals',fn ($totals) => $totals['in'] === 'Total in: 900');
        }
    }
}
