<?php

namespace Tests\Feature;

use App\{ActivityQuery, DatabaseDialect, DashboardSeries, Inventory};
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Auth, DB};
use Illuminate\Support\Str;
use Tests\TestCase;

class DatabasePortabilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_search_expiry_valuation_months_and_manila_activity_dates_on_the_selected_driver(): void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-13 16:01:00','UTC'));
        $admin = User::factory()->create(['role'=>'admin']); $this->actingAs($admin);
        $category = DB::table('categories')->insertGetId(['name'=>'Medical Consumables','category_code'=>'MC']);
        $supplier = DB::table('suppliers')->insertGetId(['name'=>'Supply Partner']);
        $items = [];
        foreach (['Gauze'=>true,'Tray'=>false] as $name=>$tracking) $items[$name] = DB::table('items')->insertGetId([
            'name'=>$name,'code'=>$name,'category_id'=>$category,'unit'=>'piece','expiry_tracked'=>$tracking,'batch_tracked'=>false,
        ]);
        $inventory = new Inventory;
        $inventory->post('in',['posted_on'=>Inventory::today(),'supplier_id'=>$supplier,'lines'=>[
            ['item_id'=>$items['Gauze'],'quantity'=>5,'unit_cost'=>'10.000000','lot'=>'TODAY','expiry_date'=>Inventory::today()],
            ['item_id'=>$items['Gauze'],'quantity'=>5,'unit_cost'=>'20.000000','lot'=>'NEXT','expiry_date'=>'2026-12-15'],
            ['item_id'=>$items['Tray'],'quantity'=>4,'unit_cost'=>'2.500000','lot'=>null,'expiry_date'=>null],
        ]]);
        DB::table('stock_batches')->where('lot','TODAY')->update(['quarantined'=>true]);
        $inventory->post('out',['posted_on'=>Inventory::today(),'requester'=>'Clinic','lines'=>[['item_id'=>$items['Gauze'],'quantity'=>1]]]);
        $stock = Inventory::stock()->get()->keyBy('name');
        $this->assertSame(0,bccomp((string)$stock['Gauze']->average_cost,'15.000000',6));
        $this->assertEquals(9,$stock['Gauze']->on_hand); $this->assertEquals(4,$stock['Gauze']->available);
        $this->assertSame(0,bccomp((string)Inventory::figures()->value,'145.000000',6));
        $this->assertSame(1,Inventory::expired()->count());
        $this->get('/catalog/items?q=GAUZE')->assertOk()->assertViewHas('rows',fn ($r) => $r->total()===1);
        $this->get('/reports/stock?q=gAuZe')->assertOk()->assertViewHas('rows',fn ($r) => $r->total()===1);
        $this->get('/transactions/history?q=sUPPLY')->assertOk()->assertViewHas('rows',fn ($r) => $r->total()===1);
        $this->assertSame(['label'=>'Dec','in'=>14,'out'=>1,'net'=>13],DashboardSeries::months(2026)[11]);
        $events = ActivityQuery::filtered(ActivityQuery::scope($admin),['from'=>'2026-12-14','to'=>'2026-12-14'])->get();
        $this->assertCount(2,$events);
        $this->assertSame('2026-12-13 16:01:00',$events->first()->created_at);
        $this->post('/catalog/categories',['name'=>'medical consumables','category_code'=>'OTHER','active'=>1])->assertSessionHasErrors('name');
    }

    public function test_case_insensitive_login_keeps_the_same_password_and_role_rules(): void
    {
        $password = Str::random(24);
        $user = User::factory()->create(['username'=>'CASE-ADMIN','role'=>'admin','password'=>$password]);
        Auth::logout();
        $this->post('/login',['username'=>'case-admin','password'=>$password])->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
    }

    public function test_postgres_query_compilation_uses_native_boolean_and_case_insensitive_operators_without_connecting(): void
    {
        $original = DB::getDefaultConnection();
        try {
            DB::setDefaultConnection('pgsql');
            $sql = Inventory::stock()->toSql();
            $this->assertStringContainsString('item.active = TRUE',$sql);
            $this->assertStringContainsString('b.quarantined = FALSE',$sql);
            $this->assertStringNotContainsString('`',$sql);
            $search = DB::table('items')->whereLike('name','%GAUZE%')->toSql();
            $this->assertStringContainsString('ilike',strtolower($search));
            $this->assertStringContainsString('~*',DatabaseDialect::legacyReference(DB::connection()));
        } finally { DB::setDefaultConnection($original); }
    }
}
