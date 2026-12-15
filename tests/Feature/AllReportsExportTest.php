<?php

namespace Tests\Feature;

use App\AllReportsExport;
use App\ExcelRuntime;
use App\ExportAccess;
use App\ExportBudget;
use App\Inventory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use Tests\TestCase;

class AllReportsExportTest extends TestCase
{
    use RefreshDatabase;

    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) if (is_resource($file)) fclose($file);
        parent::tearDown();
    }

    private function workbook(string $url = '/reports/export-all')
    {
        $response = $this->get($url)->assertOk()
            ->assertDownload('medcare-all-reports-'.Inventory::today().'.xlsx')
            ->assertHeader('Content-Type','application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $file = tmpfile();
        $this->files[] = $file;
        fwrite($file,$response->streamedContent());
        return IOFactory::load(stream_get_meta_data($file)['uri']);
    }

    public function test_combined_workbook_names_role_scope_filters_and_one_success_audit(): void
    {
        $this->travelTo(now('Asia/Manila')->setDate(2026,12,11));
        $admin = User::factory()->create(['role'=>'admin','name'=>'Administrator']);
        $staff = User::factory()->create(['role'=>'staff','name'=>'Staff member']);
        foreach ([$admin,$staff] as $actor) {
            DB::table('activity_logs')->insert(['actor_id'=>$actor->id,'action'=>'login','subject'=>'users',
                'subject_id'=>$actor->id,'created_at'=>'2026-12-10 16:00:00']);
        }
        foreach ([$admin,$staff] as $actor) {
            $this->actingAs($actor);
            $this->get('/reports/stock')->assertOk()->assertSee('Export all reports')->assertSee('data-all-reports-form',false);
            $before = DB::table('activity_logs')->where('action','excel_export')->count();
            $book = $this->workbook('/reports/export-all?q=ignored&actor='.$admin->id.'&status=invalid');
            $this->assertSame(['Summary','Stock summary','Transactions','Expiry watch','Delivery history','Activity log'],$book->getSheetNames());
            $this->assertSame(0,$book->getActiveSheetIndex());
            $this->assertStringContainsString('2026-11-12 to 2026-12-11',$book->getSheet(0)->getCell('A5')->getValue());
            $this->assertStringContainsString($actor->name,$book->getSheet(0)->getCell('A4')->getValue());
            $activity = $book->getSheetByName('Activity log');
            $actors = array_column(array_slice($activity->toArray(),7),1);
            if ($actor === $staff) {
                $this->assertNotContains($admin->name,$actors);
                $this->assertSame([$staff->name],$actors);
            }
            $this->assertSame($before+1,DB::table('activity_logs')->where('action','excel_export')->count());
            $entry = DB::table('activity_logs')->where('action','excel_export')->latest('id')->first();
            $details = json_decode($entry->details,true);
            $this->assertSame('all-reports',$details['report']);
            $this->assertCount(5,$details['sheets']);
            $this->assertSame('Exported all reports to Excel (5 sheets). Date range: 2026-11-12 to 2026-12-11.',
                \App\ActivityLog::describe('excel_export',$details));
            $book->disconnectWorksheets();
        }
    }

    public function test_workbook_matches_individual_stock_values_dates_and_literal_strings(): void
    {
        $this->actingAs(User::factory()->create(['role'=>'admin']));
        $category = DB::table('categories')->insertGetId(['name'=>'Equipment','category_code'=>'CE']);
        $supplier = DB::table('suppliers')->insertGetId(['name'=>'Supply']);
        $id = DB::table('items')->insertGetId(['category_id'=>$category,'name'=>'=Ward','code'=>'+CODE',
            'unit'=>'box','expiry_tracked'=>false,'reorder_level'=>2,'average_cost'=>'1.234567']);
        DB::table('stock_batches')->insert(['item_id'=>$id,'supplier_id'=>$supplier,'received_on'=>Inventory::today(),
            'remaining'=>3,'receipt_cost'=>1,'quarantined'=>true]);
        DB::table('inventory_transactions')->insert(['reference'=>'=Delivery','type'=>'in','supplier_id'=>$supplier,
            'actor_id'=>auth()->id(),'posted_on'=>Inventory::today()]);
        $book = $this->workbook();
        $sheet = $book->getSheetByName('Stock summary');
        $this->assertSame(DataType::TYPE_STRING,$sheet->getCell('B8')->getDataType());
        $this->assertSame('=Ward',$sheet->getCell('B8')->getValue());
        $this->assertSame(DataType::TYPE_NUMERIC,$sheet->getCell('J8')->getDataType());
        $this->assertEquals(3.703701,$sheet->getCell('J8')->getValue());
        $this->assertEquals(3.70,$sheet->getCell('J9')->getValue());
        $this->assertSame('A8',$sheet->getFreezePane());
        $this->assertSame('FCE3E2',$sheet->getStyle('A8')->getFill()->getStartColor()->getRGB());
        $this->assertSame(DataType::TYPE_NUMERIC,$book->getSheetByName('Transactions')->getCell('C8')->getDataType());
        $rows = $book->getSheet(0)->toArray(null,false,false);
        $figures = [];
        foreach ($rows as $row) $figures[$row[0] ?? ''] = $row[1] ?? null;
        $this->assertEquals(Inventory::figures()->value,$sheet->getCell('J8')->getValue());
        $this->assertEquals(3.70,$figures['Inventory value (PHP)']);
        $this->assertEquals(1,$figures['Total items']);
        $this->assertEquals(1,$figures['Low-stock count']);
        $this->assertEquals(1,$figures['Out-of-stock count']);
        $file = tmpfile();
        $this->files[] = $file;
        fwrite($file,$this->get('/reports/stock?export=xlsx')->assertOk()->streamedContent());
        $individual = IOFactory::load(stream_get_meta_data($file)['uri']);
        $this->assertSame($individual->getActiveSheet()->rangeToArray('A7:L9',null,false,false),
            $sheet->rangeToArray('A7:L9',null,false,false));
        $individual->disconnectWorksheets();
        $book->disconnectWorksheets();
    }

    public function test_date_validation_missing_library_and_resource_failure_are_friendly_and_not_audited(): void
    {
        $this->get('/reports/export-all')->assertRedirect('/login');
        $this->actingAs(User::factory()->create(['role'=>'staff']));
        foreach (['from=2026-12-12&to=2026-12-11','from=2025-01-01&to=2026-12-11'] as $query) {
            $this->get('/reports/export-all?'.$query)->assertRedirect('/reports/stock')->assertSessionHasErrors('from');
        }
        $this->mock(ExcelRuntime::class, fn ($mock) => $mock->shouldReceive('problem')->once()->andReturn('PhpSpreadsheet is not installed.'));
        $this->get('/reports/export-all')->assertRedirect('/reports/stock')->assertSessionHasErrors('export');
        $this->app->forgetInstance(ExcelRuntime::class);
        $this->mock(ExportBudget::class, fn ($mock) => $mock->shouldReceive('check')->andThrow(new \Error('Allowed memory size exhausted')));
        $this->get('/reports/export-all')->assertRedirect('/reports/stock')
            ->assertSessionHasErrors(['export'=>'The export is too large. Choose a shorter date range.']);
        $this->mock(ExportBudget::class, fn ($mock) => $mock->shouldReceive('check')->andThrow(new \RuntimeException('Maximum execution time exceeded')));
        $this->get('/reports/export-all')->assertRedirect('/reports/stock')->assertSessionHasErrors('export');
        $this->assertDatabaseMissing('activity_logs',['action'=>'excel_export']);
    }

    public function test_custom_date_range_filters_the_same_dates_as_the_individual_exports(): void
    {
        $this->actingAs(User::factory()->create(['role'=>'admin']));
        foreach (['2026-10-01','2026-12-11'] as $index=>$day) {
            DB::table('inventory_transactions')->insert(['actor_id'=>auth()->id(),'type'=>'out',
                'posted_on'=>$day,'reference'=>'RANGE-'.$index,'requester'=>'Ward']);
            DB::table('activity_logs')->insert(['actor_id'=>auth()->id(),'subject'=>'users','action'=>'login',
                'created_at'=>$day.' 01:00:00']);
        }
        $book = $this->workbook('/reports/export-all?from=2026-10-01&to=2026-10-01');
        $this->assertSame('RANGE-0',$book->getSheetByName('Transactions')->getCell('A8')->getValue());
        $this->assertSame(8,$book->getSheetByName('Transactions')->getHighestDataRow());
        $this->assertSame(8,$book->getSheetByName('Activity log')->getHighestDataRow());
        $book->disconnectWorksheets();
    }

    public function test_cap_notes_and_server_side_sheet_access(): void
    {
        $this->actingAs(User::factory()->create(['role'=>'admin']));
        config(['exports.all_reports_row_cap'=>2]);
        for ($i=0;$i<3;$i++) DB::table('activity_logs')->insert(['actor_id'=>auth()->id(),
            'action'=>'login','subject'=>'users','created_at'=>now()]);
        $this->mock(ExportAccess::class, function ($mock) {
            $mock->shouldReceive('allowed')->andReturnUsing(fn ($request,$path) => $path !== '/reports/expiry');
        });
        $book = $this->workbook();
        $this->assertNotContains('Expiry watch',$book->getSheetNames());
        $this->assertStringContainsString('Showing the first 2 of 3 rows',$book->getSheetByName('Activity log')->getCell('A10')->getValue());
        $this->assertStringContainsString('Showing the first 2 of 3 rows',json_encode($book->getSheet(0)->toArray()));
        $book->disconnectWorksheets();
    }
}
