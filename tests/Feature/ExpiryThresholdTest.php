<?php

namespace Tests\Feature;

use App\{ActivityLog, Inventory};
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class ExpiryThresholdTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private int $tracked;
    private int $edge;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-11 16:30:00','UTC'));
        $this->admin = User::factory()->create(['role'=>'admin']);
        $this->actingAs($this->admin);
        $category = DB::table('categories')->insertGetId(['name'=>'Medical','category_code'=>'MC']);
        $supplier = DB::table('suppliers')->insertGetId(['name'=>'Supply']);
        foreach (['tracked'=>true,'edge'=>true,'untracked'=>false] as $name=>$tracking) {
            $id = DB::table('items')->insertGetId(['name'=>$name,'code'=>$name,'category_id'=>$category,
                'unit'=>'box','reorder_level'=>1,'expiry_tracked'=>$tracking,'average_cost'=>2]);
            if ($name === 'tracked') $this->tracked = $id;
            if ($name === 'edge') $this->edge = $id;
            $days = $name === 'tracked' ? [0,30,60,90,91] : ($name === 'edge' ? [75] : [null]);
            foreach ($days as $day) DB::table('stock_batches')->insert([
                'item_id'=>$id,'supplier_id'=>$supplier,'received_on'=>'2026-12-01','receipt_cost'=>2,
                'remaining'=>$name === 'tracked' ? 10 : 1,'quarantined'=>$day === 60,
                'expiry_date'=>$day === null ? null : now('Asia/Manila')->addDays($day)->toDateString(),
            ]);
        }
        DB::table('stock_batches')->insert(['item_id'=>$this->tracked,'supplier_id'=>$supplier,
            'received_on'=>'2026-12-01','receipt_cost'=>2,'remaining'=>0,'expiry_date'=>'2026-12-20']);
    }

    public function test_setting_layout_keeps_button_after_input_and_staff_note_under_its_action(): void
    {
        foreach (['admin','staff'] as $role) {
            $this->actingAs(User::factory()->create(['role'=>$role]));
            $document = new \DOMDocument;
            @$document->loadHTML($this->get('/reports/expiry')->assertOk()->getContent());
            $x = new \DOMXPath($document);
            $form = $x->query('//section[contains(@class,"expiry-setting")]/form[contains(@class,"expiry-threshold-form")]')->item(0);
            $this->assertNotNull($form);
            $this->assertSame(1,$x->query('.//input[@id="near-expiry-days" and @aria-describedby="near-expiry-help"]',$form)->length);
            $this->assertSame(1,$x->query('.//input[@id="near-expiry-days"]/following::button[ancestor::form and normalize-space(.)="Save threshold"]',$form)->length);
            $this->assertSame(1,$x->query('./div[contains(@class,"expiry-threshold-actions")]/button',$form)->length);
            $this->assertSame($role === 'staff' ? 1 : 0,$x->query('.//button[@disabled]',$form)->length);
            $this->assertSame($role === 'staff' ? 1 : 0,$x->query('./small[contains(@class,"expiry-admin-note") and normalize-space(.)="Only administrators can change this"]',$form)->length);
            $this->assertSame(2,$x->query('//section[contains(@class,"expiry-setting")]//div[contains(@class,"expiry-window-info") and contains(@class,"muted")]/p')->length);
            $this->assertSame(1,$x->query('//section[contains(@class,"expiry-setting") and contains(@class,"no-print")]')->length);
        }
    }

    public function test_help_saved_cutoff_count_legend_and_staff_read_only_form(): void
    {
        $this->assertSame(90,Inventory::nearExpiryDays());
        $page = $this->get('/reports/expiry')->assertOk()
            ->assertSee('Batches that expire within this many days are flagged as near expiry.')
            ->assertSee('Currently flags batches expiring on or before 2027-03-12 (90 days from today).')
            ->assertSee('4 batches are in this window now.')
            ->assertSee('Expiry-tracked batches within the 90-day warning window.')
            ->assertSee('on or past the expiry date')->assertSee('Near-expiry window: 90 days')
            ->assertSee('inputmode="numeric"',false)->assertSee('max="365"',false);
        $this->assertSame(4,$page->viewData('expiryWindow')['count']);
        $this->assertSame(1,Inventory::expired()->count());
        $this->get('/reports/expiry?status=near')->assertViewHas('rows',fn ($rows) => $rows->total() === 4);
        $this->actingAs(User::factory()->create(['role'=>'staff']));
        $staff = $this->get('/reports/expiry')->assertOk()->assertSee('Only administrators can change this');
        $this->assertMatchesRegularExpression('/<input[^>]*name="near_expiry_days"[^>]*disabled/s',$staff->getContent());
        $this->post('/expiry/settings',['near_expiry_days'=>60])->assertForbidden();
        $this->assertSame(90,Inventory::nearExpiryDays());
        $this->assertDatabaseMissing('activity_logs',['action'=>'expiry_settings_updated']);
    }

    public function test_real_changes_record_old_new_actor_and_time_without_stock_changes_or_duplicate_events(): void
    {
        $before = [];
        foreach (['items','stock_batches','inventory_transactions','transaction_lines'] as $table) $before[$table] = DB::table($table)->get()->toJson();
        $this->from('/reports/expiry')->post('/expiry/settings',['near_expiry_days'=>90])->assertRedirect('/reports/expiry');
        $this->assertDatabaseMissing('activity_logs',['action'=>'expiry_settings_updated']);
        $this->post('/expiry/settings',['near_expiry_days'=>60])->assertRedirect('/reports/expiry')
            ->assertSessionHas('status','Near-expiry warning set to 60 days. This changes which batches are flagged; no stock records were changed.');
        $this->post('/expiry/settings',['near_expiry_days'=>60])->assertRedirect('/reports/expiry');
        $entry = DB::table('activity_logs')->where('action','expiry_settings_updated')->sole();
        $details = json_decode($entry->details,true);
        $this->assertSame(['old'=>90,'new'=>60],$details);
        $this->assertEquals($this->admin->id,$entry->actor_id);
        $this->assertNotNull($entry->created_at);
        $this->assertSame('Changed the near-expiry warning from 90 to 60 days.',ActivityLog::describe($entry->action,$details));
        foreach ($before as $table=>$snapshot) $this->assertTrue($snapshot === DB::table($table)->get()->toJson(),$table.' changed');
    }

    public function test_invalid_values_preserve_input_and_setting_with_a_field_error(): void
    {
        DB::table('inventory_settings')->insert(['id'=>1,'near_expiry_days'=>90]);
        foreach ([0,366,-5,'12.5','text',''] as $invalid) {
            $this->from('/reports/expiry')->post('/expiry/settings',['near_expiry_days'=>$invalid])
                ->assertSessionHasErrors(['near_expiry_days'=>'Enter a whole number of days from 1 to 365.'])
                ->assertSessionHas('_old_input',fn ($input) => array_key_exists('near_expiry_days',$input)
                    && $input['near_expiry_days'] === ($invalid === '' ? null : $invalid));
            $page = $this->get('/reports/expiry')->assertOk()->assertSee('id="near-expiry-error"',false)
                ->assertSee('Enter a whole number of days from 1 to 365.');
            $page->assertSee('value="'.e((string) $invalid).'"',false);
            $this->assertSame(90,Inventory::nearExpiryDays());
        }
        $this->assertDatabaseMissing('activity_logs',['action'=>'expiry_settings_updated']);
    }

    public function test_all_consumers_refresh_from_the_saved_value_and_expiry_date_itself_stays_expired(): void
    {
        $beforeStock = Inventory::stock()->orderBy('i.id')->get()->toJson();
        $beforeFlags = $this->get('/catalog/items')->viewData('batches');
        $this->assertEquals(1,$beforeFlags->get($this->edge)->near_expiry);
        $this->from('/reports/expiry')->post('/expiry/settings',['near_expiry_days'=>60])->assertSessionHasNoErrors();
        $page = $this->get('/reports/expiry')->assertOk()->assertSee('60-day warning window')
            ->assertSee('2027-02-10 (60 days from today).')->assertSee('2 batches are in this window now.');
        $this->assertSame(3,$page->viewData('rows')->total());
        $dashboard = $this->get('/')->assertOk()->assertViewHas('threshold',60)->assertViewHas('near',2);
        $this->assertSame([1,1,1,3],array_column($dashboard->viewData('expiryRisk'),'count'));
        $this->get('/reports/stock')->assertOk()->assertViewHas('threshold',60)
            ->assertViewHas('expiryRisk',$dashboard->viewData('expiryRisk'));
        $flags = $this->get('/catalog/items')->viewData('batches');
        $this->assertEquals(0,$flags->get($this->edge)->near_expiry);
        $this->assertEquals(20,$flags->get($this->tracked)->near_expiry);
        $this->assertSame(1,Inventory::expired()->where('b.expiry_date','2026-12-12')->count());
        $this->assertSame($beforeStock,Inventory::stock()->orderBy('i.id')->get()->toJson());
        foreach ([1,365] as $boundary) {
            $this->post('/expiry/settings',['near_expiry_days'=>$boundary])->assertSessionHasNoErrors();
            $this->assertSame($boundary,Inventory::nearExpiryDays());
        }
    }

    public function test_expiry_excel_title_blocks_show_the_saved_window(): void
    {
        $this->post('/expiry/settings',['near_expiry_days'=>60])->assertSessionHasNoErrors();
        foreach (['/reports/expiry?export=xlsx','/reports/export-all?from=2026-12-12&to=2027-03-12'] as $url) {
            $file = tmpfile();
            try {
                fwrite($file,$this->get($url)->assertOk()->streamedContent());
                $book = IOFactory::load(stream_get_meta_data($file)['uri']);
                $sheet = str_contains($url,'export-all') ? $book->getSheetByName('Expiry watch') : $book->getActiveSheet();
                $this->assertStringContainsString('Near-expiry window: 60 days',$sheet->getCell('A5')->getValue());
                $book->disconnectWorksheets();
            } finally { fclose($file); }
        }
    }
}
