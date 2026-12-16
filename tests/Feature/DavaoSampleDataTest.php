<?php

namespace Tests\Feature;

use App\{ActivityLog, Inventory};
use App\Models\User;
use Database\Seeders\{DemoSeeder, MedcareDavaoSampleDataSeeder as Sample};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Auth, DB};
use RuntimeException;
use Tests\TestCase;
use Illuminate\Support\Facades\{Artisan, Log};
use App\SampleDataFailure;

class DavaoSampleDataTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_failures_are_specific_logged_and_collect_all_conflicts(): void
    {
        $this->artisan('medcare:seed-sample-data')->expectsOutput('[ADMIN] FAILED no user with administrator role')->assertFailed();
        $this->admin();
        DB::table('users')->where('username','admin')->update(['active'=>false]);
        DB::table('categories')->insert(['name'=>'Medical consumables','category_code'=>'MC','active'=>false]);
        DB::table('suppliers')->insert(['name'=>Sample::suppliers()[0][0],'active'=>false]);
        Artisan::call('medcare:seed-sample-data',['--force'=>true]);
        $output=Artisan::output();
        $this->assertStringContainsString('[ADMIN] FAILED administrator accounts are inactive',$output);
        $this->assertStringContainsString('[CONFLICT] OK categories Medical consumables existing id=',$output);
        $this->assertStringContainsString('[CONFLICT] OK suppliers Demo Amihan Crate Trading existing id=',$output);
        $log=file_get_contents(storage_path('logs/laravel.log'));
        $this->assertStringContainsString('[ADMIN] FAILED administrator accounts are inactive',$log);
        $this->assertDatabaseCount('inventory_transactions',0);
    }

    public function test_name_and_sku_collisions_are_skipped_and_legacy_errors_only_warn(): void
    {
        $this->seed(DemoSeeder::class);
        $category=DB::table('categories')->insertGetId(['name'=>'Legacy category','category_code'=>'OLD']);
        $number=(int)DB::table('item_sku_sequences')->where('id',1)->value('last_number')+1;
        $collision=DB::table('items')->insertGetId(['name'=>'Legacy other product','code'=>'DMC-WCFA-'.str_pad((string)$number,6,'0',STR_PAD_LEFT),'category_id'=>$category,'unit'=>'piece','active'=>true,'expiry_tracked'=>false]);
        $legacy=DB::table('stock_batches')->insertGetId(['item_id'=>$collision,'supplier_id'=>DB::table('suppliers')->value('id'),'received_on'=>Inventory::today(),'remaining'=>7,'receipt_cost'=>'1.00']);
        $before=DB::table('stock_batches')->find($legacy);
        Artisan::call('medcare:seed-sample-data',['--force'=>true]);
        $output=Artisan::output();
        $this->assertStringContainsString('[CONFLICT] OK SKIP item Surgical gauze rolls SKU=',$output);
        $this->assertStringContainsString('[CONFLICT] OK SKIP item Nitrile examination gloves existing id=',$output);
        $this->assertStringContainsString('[INTEGRITY] WARNING unrelated existing data',$output);
        $this->assertStringContainsString('7 versus 0',$output);
        $this->assertDatabaseHas('items',['name'=>'Adhesive plaster rolls']);
        $this->assertSame((array)$before,(array)DB::table('stock_batches')->find($legacy));
        $this->assertDatabaseMissing('items',['name'=>'Surgical gauze rolls']);
        $this->assertSame(0,DB::table('transaction_lines')->where('item_id',$collision)->count());
        $this->assertDatabaseCount('inventory_transactions',208);
        $this->artisan('medcare:seed-sample-data',['--check'=>true])->assertSuccessful();
    }

    public function test_strict_sample_integrity_reports_all_disagreements_and_rolls_back(): void
    {
        $this->admin();
        $this->artisan('medcare:seed-sample-data',['--force'=>true])->assertSuccessful();
        $marker=json_decode(DB::table('activity_logs')->where('action',Sample::MARKER)->value('details'),true);
        $batch=DB::table('stock_batches')->whereIn('item_id',$marker['item_ids'])->first();
        DB::table('stock_batches')->where('id',$batch->id)->increment('remaining',4);
        $transaction=$marker['transaction_ids'][0];
        DB::table('activity_logs')->where('subject','inventory_transactions')->where('subject_id',$transaction)->delete();
        $before=$this->snapshot();
        $this->assertSame(1,Artisan::call('medcare:seed-sample-data',['--check'=>true]));
        $output=Artisan::output();
        $this->assertStringContainsString('[INTEGRITY] FAILED DMC-',$output);
        $this->assertStringContainsString('balance / ledger:',$output);
        $this->assertStringContainsString('audit count: 0 versus minimum 1',$output);
        $this->assertSame($before,$this->snapshot());
    }

    public function test_database_errors_never_output_or_log_exception_text(): void
    {
        $database=DB::getFacadeRoot();
        $sentinel='sensitive-test-sentinel-not-a-real-secret';
        try {
            DB::partialMock()->shouldReceive('connection')->once()->andThrow(new \PDOException($sentinel));
            $this->assertSame(1,Artisan::call('medcare:seed-sample-data',['--force'=>true]));
            $output=Artisan::output();
        } finally { DB::swap($database); }
        $this->assertStringContainsString('[DB] FAILED connection or transaction problem; class=PDOException; SQLSTATE=unavailable',$output);
        $this->assertStringNotContainsString($sentinel,$output);
        $this->assertStringNotContainsString($sentinel,file_get_contents(storage_path('logs/laravel.log')));
        $this->assertDatabaseCount('items',0);
        $sqlError=new \PDOException($sentinel);
        $sqlError->errorInfo=['08006'];
        $this->assertSame('[DB] FAILED connection or transaction problem; class=PDOException; SQLSTATE=08006',SampleDataFailure::database($sqlError));
    }

    public function test_post_creation_integrity_failures_all_print_and_rollback_every_row(): void
    {
        $this->admin(); $before=$this->snapshot();
        $seeder=\Mockery::mock(Sample::class)->makePartial();
        $seeder->shouldReceive('inspectIntegrity')->andReturnUsing(fn($ids,$transactions)=>$ids===null ? [] : [
            '[INTEGRITY] FAILED Demo SKU On hand / batch sum: 35 versus 31',
            '[INTEGRITY] FAILED Demo SKU Available / On hand: 36 versus 35',
        ]);
        $this->app->instance(Sample::class,$seeder);
        $this->artisan('medcare:seed-sample-data',['--force'=>true])
            ->expectsOutput('[INTEGRITY] FAILED Demo SKU On hand / batch sum: 35 versus 31')
            ->expectsOutput('[INTEGRITY] FAILED Demo SKU Available / On hand: 36 versus 35')->assertFailed();
        $this->assertSame($before,$this->snapshot());
    }

    private function admin(): void
    {
        User::factory()->create(['username'=>'admin','name'=>'Demo Administrator','role'=>'admin','active'=>true]);
    }

    private function snapshot(): array
    {
        $snapshot=[];
        foreach (['categories','suppliers','items','stock_batches','inventory_transactions','transaction_lines',
            'purchase_orders','purchase_order_lines','activity_logs','users','item_sku_sequences','adjustment_reference_sequences','item_sku_reservations'] as $table) {
            $snapshot[$table]=DB::table($table)->orderBy('id')->get()->toJson();
        }
        return $snapshot;
    }

    public function test_dry_run_and_direct_seeder_write_nothing_without_force(): void
    {
        $this->admin(); $before=$this->snapshot();
        $this->artisan('medcare:seed-sample-data')->expectsOutputToContain('DRY RUN')->assertSuccessful();
        $this->seed(Sample::class);
        $this->assertSame($before,$this->snapshot());
    }

    public function test_full_run_counts_scenarios_integrity_audit_and_idempotence(): void
    {
        $this->admin();
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-15 14:30:00','Asia/Manila'));
        $clock=now()->toIso8601String(); $user=Auth::user();
        $this->artisan('medcare:seed-sample-data',['--force'=>true])->assertSuccessful();
        foreach (['categories'=>6,'suppliers'=>8,'items'=>40,'inventory_transactions'=>200,'purchase_orders'=>3,'users'=>1] as $table=>$count) {
            $this->assertDatabaseCount($table,$count);
        }
        $this->assertSame($clock,now()->toIso8601String());
        $this->assertSame($user,Auth::user());
        $this->assertSame(2,DB::table('inventory_transactions')->where('type','reversal')->count());
        $this->assertSame(3,DB::table('inventory_transactions')->where('type','adjustment')->count());
        $this->assertSame(['ordered','partial','received'],DB::table('purchase_orders')->orderBy('id')->pluck('status')->all());
        $this->assertSame(1,DB::table('stock_batches')->where('expiry_date','<=',Inventory::today())->count());
        $this->assertGreaterThan(0,Inventory::nearExpiryWindow(Inventory::nearExpiryDays())['count']);
        $this->assertSame(1,(clone Inventory::stock())->where('i.active',true)->whereRaw('COALESCE(balance.available,0) = 0')->count());
        $this->assertSame(3,(clone Inventory::stock())->where('i.active',true)->whereRaw('COALESCE(balance.available,0) > 0 AND COALESCE(balance.available,0) < i.reorder_level')->count());
        $this->assertGreaterThan(200,DB::table('activity_logs')->count());
        $this->assertGreaterThan(0,DB::table('items')->where('expiry_tracked',false)->count());
        $last=null;
        foreach (DB::table('inventory_transactions')->orderBy('id')->get() as $row) {
            $this->assertGreaterThanOrEqual(now('Asia/Manila')->subDays(Sample::DAYS_BACK)->toDateString(),$row->posted_on);
            $this->assertLessThanOrEqual(Inventory::today(),$row->posted_on);
            if ($last!==null) $this->assertGreaterThanOrEqual($last,$row->posted_on);
            $last=$row->posted_on;
            $this->assertDatabaseHas('activity_logs',['subject'=>'inventory_transactions','subject_id'=>$row->id,'action'=>'stock_'.$row->type]);
        }
        foreach (DB::table('activity_logs')->get() as $log) {
            $this->assertNotSame('',ActivityLog::describe($log->action,$log->details));
        }
        $before=$this->snapshot();
        $this->artisan('medcare:seed-sample-data',['--force'=>true])->expectsOutput('[IDEMPOTENCY] OK already seeded; no writes')->expectsOutput('already seeded')->assertSuccessful();
        $this->artisan('medcare:seed-sample-data',['--check'=>true])->expectsOutputToContain('PASS:')->assertSuccessful();
        $this->assertSame($before,$this->snapshot());
        $this->assertStringStartsWith('PASS:',app(Sample::class)->integrity()['checks']);
        $this->assertFefo();
        // Real names are a test-only exclusion list, never part of generated data/docs.
        $blocked=['Davao Doctors Hospital','Brokenshire','Metro Davao Medical','Davao Light','Phoenix Petroleum'];
        $generated=strtolower(implode(' ',[DB::table('suppliers')->get()->toJson(),DB::table('items')->get()->toJson(),
            DB::table('inventory_transactions')->get()->toJson(),DB::table('categories')->get()->toJson()]));
        foreach ($blocked as $name) $this->assertStringNotContainsString(strtolower($name),$generated);
    }

    private function assertFefo(): void
    {
        $remaining=[]; $checked=0;
        foreach (DB::table('transaction_lines')->orderBy('id')->get() as $line) {
            $transaction=DB::table('inventory_transactions')->find($line->inventory_transaction_id);
            $batch=DB::table('stock_batches')->find($line->stock_batch_id);
            if ($transaction->type==='out') {
                $item=DB::table('items')->find($line->item_id);
                if ($item->expiry_tracked) {
                    $eligible=DB::table('stock_batches')->where('item_id',$item->id)
                        ->where('received_on','<=',$transaction->posted_on)->where('expiry_date','>',$transaction->posted_on)
                        ->orderBy('expiry_date')->orderBy('received_on')->orderBy('id')->get();
                    $first=$eligible->first(fn($b)=>($remaining[$b->id] ?? 0)>0);
                    $this->assertNotNull($first);
                    $this->assertSame($first->id,$batch->id);
                    $checked++;
                }
                $this->assertGreaterThanOrEqual(abs($line->quantity),$remaining[$batch->id]);
            }
            $remaining[$batch->id]=($remaining[$batch->id] ?? 0)+(int)$line->quantity;
            $this->assertGreaterThanOrEqual(0,$remaining[$batch->id]);
        }
        $this->assertGreaterThan(0,$checked);
    }

    public function test_existing_demo_records_are_reused_without_modification(): void
    {
        $this->seed(DemoSeeder::class);
        $before=$this->snapshot();
        $this->artisan('medcare:seed-sample-data',['--force'=>true])->assertSuccessful();
        foreach ($before as $table=>$json) {
            if (in_array($table,['item_sku_sequences','adjustment_reference_sequences'],true)) continue;
            $original=json_decode($json,true);
            $ids=array_column($original,'id');
            $this->assertSame($original,json_decode(DB::table($table)->whereIn('id',$ids)->orderBy('id')->get()->toJson(),true));
        }
        $this->assertDatabaseCount('categories',6);
        $this->assertDatabaseCount('inventory_transactions',208);
        $this->assertSame(1,DB::table('items')->where('name','Nitrile examination gloves')->count());
    }

    public function test_failure_rolls_back_all_generated_rows_and_restores_auth_and_clock(): void
    {
        // No active admin: fail without creating any sample records.
        $before=$this->snapshot(); $clock=now()->toDateString();
        $this->artisan('medcare:seed-sample-data',['--force'=>true])->assertFailed();
        $this->assertSame($before,$this->snapshot());
        $this->assertSame($clock,now()->toDateString());
        $this->assertNull(Auth::user());
    }

    public function test_catalog_conflict_rolls_back_partial_work_without_changing_existing_data(): void
    {
        $this->admin();
        // Existing disabled category is preserved; item creation must reject it.
        $this->actingAs(User::where('username','admin')->first());
        $this->post('/catalog/categories',['name'=>'Different existing category','category_code'=>'MC','active'=>1])->assertRedirect();
        $before=$this->snapshot();
        $this->artisan('medcare:seed-sample-data',['--force'=>true])->assertFailed();
        $this->assertSame($before,$this->snapshot());
    }

    public function test_test_database_is_refused_outside_the_test_environment(): void
    {
        $this->app->detectEnvironment(fn()=>'production');
        try {
            $this->expectException(RuntimeException::class);
            Sample::guardDatabase();
        } finally {
            $this->app->detectEnvironment(fn()=>'testing');
        }
    }
}
