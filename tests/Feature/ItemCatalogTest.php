<?php

namespace Tests\Feature;

use App\Inventory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ItemCatalogTest extends TestCase
{
    use RefreshDatabase;

    private int $category;
    private int $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->category = DB::table('categories')->insertGetId(['name'=>'Equipment','category_code'=>'CE']);
        $this->supplier = DB::table('suppliers')->insertGetId(['name'=>'Delivery partner']);
    }

    private function item(string $name, bool $tracked = false, bool $active = true): int
    {
        return DB::table('items')->insertGetId(['name'=>$name,'category_id'=>$this->category,'code'=>'CODE-'.$name,
            'unit'=>'box','expiry_tracked'=>$tracked,'active'=>$active,'reorder_level'=>2,'average_cost'=>'2.345678']);
    }

    private function batch(int $id, int $units, ?string $expiry, bool $quarantine = false): void
    {
        DB::table('stock_batches')->insert(['item_id'=>$id,'supplier_id'=>$this->supplier,'expiry_date'=>$expiry,
            'lot'=>'Example','received_on'=>'2026-01-01','remaining'=>$units,'receipt_cost'=>2,'quarantined'=>$quarantine]);
    }

    public function test_low_stock_checkbox_keeps_its_query_and_is_grouped_with_filter_actions(): void
    {
        foreach (['admin','staff'] as $role) {
            $this->actingAs(User::factory()->create(['role'=>$role]));
            $page = $this->get('/catalog/items?low=1')->assertOk();
            $this->assertMatchesRegularExpression('/<div class="item-filter-actions">.*?<label class="low-stock-filter"[^>]*>\s*<input[^>]*id="low-stock-only"[^>]*type="checkbox"[^>]*name="low"[^>]*value="1"[^>]*checked[^>]*>\s*<span>Low stock only<\/span>\s*<\/label>.*?Apply filters.*?Reset/s',$page->getContent());
            $page->assertSee('aria-label="Low stock only"',false)->assertSee('low=1');
            $out = $this->get('/catalog/items?stock=out')->assertOk();
            $out->assertSee('name="stock" value="out" checked',false)->assertSee('Out of stock only');
        }
    }

    public function test_catalog_figures_actions_dates_flags_and_print_markup(): void
    {
        $this->travelTo(now('Asia/Manila')->setDate(2026, 12, 10));
        DB::table('inventory_settings')->insert(['id'=>1,'near_expiry_days'=>7]);
        $id = $this->item('Masks', true);
        $this->batch($id, 1, '2026-12-17');
        $this->batch($id, 1, '2026-12-18');
        $this->batch($id, 1, Inventory::today(), true);
        $this->batch($id, 0, '2026-12-11');
        $this->item('Retired', false, false);
        $this->actingAs(User::factory()->create(['role'=>'staff']));
        $page = $this->get('/catalog/items')->assertOk()->assertSee('Next expiry 2026-12-17')
            ->assertSee('Expired: 1 unit')->assertSee('Near expiry: 1 unit')->assertSee('Quarantined: 1 unit')
            ->assertSee('stock-low')->assertSee('stock-out')->assertSee('Page total: PHP ₱7.04')
            ->assertSee('Inactive')->assertDontSee('>Active</span>', false)->assertSee('No stock on hand')
            ->assertSee('Stock in Masks')->assertDontSee('Stock in Retired')->assertDontSee('Edit Masks')->assertDontSee('Add item')
            ->assertSee('Export Excel')->assertSee('item-filters')->assertSee('filter no-print')->assertSee('ledger-heading')
            ->assertSee('low=1')->assertSee('stock=out');
        $summary = $page->viewData('summary');
        $this->assertEquals([2,1,1,'7.037034'], [$summary->total,$summary->low,$summary->empty_count,$summary->value]);
        $this->get('/catalog/items?low=1')->assertViewHas('rows', fn ($r) => $r->pluck('name')->all() === ['Masks']);
        $this->get('/catalog/items?stock=out')->assertViewHas('rows', fn ($r) => $r->pluck('name')->all() === ['Retired']);
        $this->actingAs(User::factory()->create(['role'=>'admin']));
        $this->get('/catalog/items')->assertSee('Edit Masks')->assertSee('Add item');
        $this->get('/stock/in?item_id='.$id)->assertSee('selected');
    }

    public function test_filters_sort_and_pagination_preserve_the_matching_set(): void
    {
        $this->actingAs(User::factory()->create(['role'=>'admin']));
        for ($n=1; $n<=16; $n++) {
            $this->batch($this->item(sprintf('Tray%02d',$n)), 2, null);
        }
        $this->item('Retired', true, false);
        $query = ['q'=>'code-tray','issue'=>'FIFO','status'=>'1','category'=>$this->category,'supplier'=>$this->supplier,
            'low'=>'1','sort'=>'name','direction'=>'desc'];
        $page = $this->get('/catalog/items?'.http_build_query($query))->assertOk()->assertSee('Oldest received 2026-01-01')
            ->assertSee('Showing 1 to 15 of 16 items')->assertSee('aria-sort="descending"',false);
        $rows = $page->viewData('rows');
        parse_str(parse_url($rows->nextPageUrl(), PHP_URL_QUERY), $next);
        foreach ($query as $key=>$value) {
            $this->assertEquals($value,$next[$key]);
        }
        $this->assertSame('Tray16', $rows->first()->name);
        $this->get($rows->nextPageUrl())->assertSee('Showing 16 to 16 of 16 items')->assertSee('Page total: PHP ₱4.69');
        foreach (['supplier'=>999,'category'=>999,'status'=>'0','issue'=>'FEFO','q'=>'unknown'] as $key=>$value) {
            $this->get('/catalog/items?'.http_build_query(array_replace($query,[$key=>$value])))
                ->assertSee('No matching records.');
        }
        foreach (['category','available','value'] as $sort) {
            $this->get('/catalog/items?sort='.$sort)->assertOk()->assertViewHas('sort',$sort);
        }
    }

    public function test_catalog_query_count_is_constant_as_row_count_grows(): void
    {
        foreach (['admin','staff'] as $role) {
            $this->actingAs(User::factory()->create(['role'=>$role]));
            $counts = [];
            foreach ([1,15] as $size) {
                for ($i=0;$i<$size;$i++) {
                    $this->item($role.$size.'-'.$i);
                }
                DB::enableQueryLog();
                DB::flushQueryLog();
                $this->get('/catalog/items')->assertOk();
                $counts[] = count(DB::getQueryLog());
                DB::disableQueryLog();
            }
            $this->assertSame($counts[0],$counts[1]);
            $this->assertSame($role === 'admin' ? 7 : 8, $counts[0]);
        }
    }
}
