<?php

namespace Tests\Feature;

use App\ActivityLog;
use App\Inventory;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use Tests\TestCase;

class ActivityCompletionTest extends TestCase
{
    use RefreshDatabase;

    public function test_records_link_only_to_existing_permitted_pages_and_log_rows_are_preserved(): void
    {
        $staff = User::factory()->create();
        $admin = User::factory()->create(['role'=>'admin']);
        $category = DB::table('categories')->insertGetId(['name'=>'Supplies','category_code'=>'MC']);
        $item = DB::table('items')->insertGetId(['name'=>'Gauze','code'=>'GAUZE','unit'=>'box','category_id'=>$category,'expiry_tracked'=>true]);
        foreach (['items'=>$item,'users'=>$staff->id,'stock_batches'=>500,'permission_requests'=>500] as $subject=>$id) {
            DB::table('activity_logs')->insert(['actor_id'=>$staff->id,'subject'=>$subject,'subject_id'=>$id,
                'action'=>'updated','details'=>json_encode(['name'=>'<img src=x onerror=alert(1)>']),'created_at'=>now()]);
        }
        $before = DB::table('activity_logs')->orderBy('id')->get()->toJson();
        $page = $this->actingAs($staff)->get('/reports/activity')->assertOk()->assertDontSee('<img src=x', false)
            ->assertSee('&lt;img src=x onerror=alert(1)&gt;', false)->assertSee('User #'.$staff->id);
        $this->assertNull($page->viewData('rows')->firstWhere('subject','items')->record_url);
        $this->assertNull($page->viewData('rows')->firstWhere('subject','stock_batches')->record_url);
        $this->assertNull($page->viewData('rows')->firstWhere('subject','permission_requests')->record_url);
        $rows = $this->actingAs($admin)->get('/reports/activity')->assertOk()->viewData('rows');
        $this->assertSame(url('/catalog/items/edit/'.$item), $rows->firstWhere('subject','items')->record_url);
        DB::table('activity_logs')->insert(['actor_id'=>$staff->id,'subject'=>'items','subject_id'=>999,
            'action'=>'updated','created_at'=>now()]);
        $this->assertNull($this->get('/reports/activity')->viewData('rows')->firstWhere('subject_id',999)->record_url);
        $this->assertSame($before, DB::table('activity_logs')->where('subject_id','!=',999)->orderBy('id')->get()->toJson());
    }

    public function test_export_uses_the_visible_description_redaction_and_manila_timestamp(): void
    {
        $staff = User::factory()->create();
        $admin = User::factory()->create(['role'=>'admin']);
        foreach ([$staff,$admin] as $actor) {
            DB::table('activity_logs')->insert(['actor_id'=>$actor->id,'action'=>'unknown_event','subject'=>'example',
                'details'=>json_encode(['note'=>'=Ward <b>A</b>','nested'=>['apiKey'=>'hidden-fixture']]),
                'created_at'=>'2026-12-09 16:01:00']);
        }
        $this->actingAs($staff);
        $page = $this->get('/reports/activity?q=Ward&from=2026-12-10&to=2026-12-10')->assertOk();
        $response = $this->get('/reports/activity?export=xlsx&q=Ward&from=2026-12-10&to=2026-12-10&actor='.$admin->id)
            ->assertOk()->assertDownload();
        $file = tmpfile();
        fwrite($file, $response->streamedContent());
        $sheet = IOFactory::load(stream_get_meta_data($file)['uri'])->getActiveSheet();
        $this->assertSame(8, $sheet->getHighestDataRow());
        $this->assertSame($page->viewData('rows')->first()->description,$sheet->getCell('E8')->getValue());
        $this->assertSame(DataType::TYPE_STRING,$sheet->getCell('E8')->getDataType());
        $this->assertSame(DataType::TYPE_NUMERIC,$sheet->getCell('A8')->getDataType());
        $this->assertSame('2026-12-10 00:01:00',$sheet->getCell('A8')->getFormattedValue());
        $this->assertStringNotContainsString('hidden-fixture',json_encode($sheet->toArray()));
        $this->assertSame('Unknown event',$sheet->getCell('C8')->getValue());
        $this->assertDatabaseHas('activity_logs',['actor_id'=>$staff->id,'action'=>'excel_export']);
        fclose($file);
    }

    public function test_report_navigation_is_in_the_ribbon_and_print_markup_has_no_controls(): void
    {
        $this->actingAs(User::factory()->create(['role'=>'admin']));
        $response = $this->get('/reports/activity')->assertOk()->assertSee('Print current page')->assertSee('Export Excel');
        $doc = new DOMDocument;
        @$doc->loadHTML($response->getContent());
        $xpath = new DOMXPath($doc);
        foreach (['/reports/expiry','/reports/activity','/reports/stock','/transactions/history'] as $path) {
            $this->assertGreaterThan(0,$xpath->query('//*[@id="office-actions"]//a[@href="'.url($path).'"]')->length);
        }
        $this->assertSame(1,$xpath->query('//*[@id="office-actions"]//a[@href="'.url('/permissions').'"]')->length);
        $this->assertSame(0,$xpath->query('//*[@id="panel-Reports"]//a[@href="'.url('/transactions/history?view=all').'"]')->length);
        $this->assertSame(1,$xpath->query('//*[@id="panel-Monitoring"]//a[@href="'.url('/reports/activity').'" and @aria-current="page"]')->length);
        $this->assertSame(0,$xpath->query('//*[contains(concat(" ", @class, " "), " print-only ")]//*[self::form or self::input or self::button]')->length);
        $this->get('/catalog/items')->assertOk()->assertSee('href="'.url('/reports/activity').'"',false);
    }

    public function test_query_count_is_constant_per_page_with_grouped_stock_details(): void
    {
        foreach (['admin','staff'] as $role) {
            $this->actingAs(User::factory()->create(['role'=>$role]));
            $counts = [];
            foreach ([1,20] as $size) {
                for ($i=0;$i<$size;$i++) {
                    DB::table('activity_logs')->insert(['actor_id'=>auth()->id(),'action'=>'stock_in',
                        'subject'=>'inventory_transactions','subject_id'=>9000+$i,'created_at'=>now()]);
                }
                DB::enableQueryLog();
                DB::flushQueryLog();
                $this->get('/reports/activity')->assertOk();
                $counts[] = count(DB::getQueryLog());
                DB::disableQueryLog();
            }

            $this->assertSame($counts[0],$counts[1]);
            $this->assertSame(6,$counts[0]);
        }
    }
}
