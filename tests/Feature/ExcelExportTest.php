<?php

namespace Tests\Feature;

use App\ExcelRuntime;
use App\Inventory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Tests\TestCase;

class ExcelExportTest extends TestCase
{
    use RefreshDatabase;

    public function test_dependency_failure_returns_to_filtered_report_and_does_not_log_a_success(): void
    {
        $this->actingAs(User::factory()->create());
        $reason = 'the PHP zip extension is not enabled.';
        $this->mock(ExcelRuntime::class)->shouldReceive('problem')->once()->andReturn($reason);
        Log::spy();
        $this->get('/reports/stock?q=Gauze&export=xlsx')
            ->assertRedirect('/reports/stock?q=Gauze')
            ->assertSessionHasErrors(['export' => 'Excel export is unavailable on this server: '.$reason]);
        $this->get('/reports/stock?q=Gauze')->assertOk()->assertSee($reason)->assertSee('Stock summary');
        Log::shouldHaveReceived('error')->once();
        $this->assertDatabaseMissing('activity_logs', ['action' => 'excel_export']);
    }

    public function test_excel_links_preserve_filters_and_use_the_existing_access_checks(): void
    {
        foreach (['/reports/stock', '/transactions/history', '/transactions/adjustment-history', '/reports/expiry',
            '/reports/deliveries', '/reports/activity'] as $url) {
            $this->get($url.'?export=xlsx')->assertRedirect('/login');
        }
        foreach (['admin', 'staff'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]));
            foreach (['/reports/stock', '/transactions/history', '/transactions/adjustment-history', '/reports/expiry', '/reports/deliveries', '/reports/activity'] as $url) {
                $this->get($url.'?q=Gauze&page=2')->assertOk()->assertSee('Export Excel')->assertDontSee('Export CSV')
                    ->assertSee('q=Gauze&amp;export=xlsx', false);
                $this->get($url.'?export=csv&q=Gauze')->assertOk()
                    ->assertViewIs(str_starts_with($url, '/transactions') ? 'transactions' : 'report')
                    ->assertViewHas('filters', fn ($filters) => $filters === ['q' => 'Gauze'])
                    ->assertDontSee('export=csv', false);
            }
        }
        $this->get('/reports/suppliers?export=xlsx')->assertNotFound();
        $this->actingAs(User::factory()->create(['active' => false]))->get('/reports/activity?export=xlsx')->assertForbidden();
    }

    public function test_stock_workbook_preserves_strings_numeric_values_filters_and_unrounded_total(): void
    {
        $user = User::factory()->create(['role' => 'staff', 'username' => 'excel-staff']);
        $this->actingAs($user);
        $category = DB::table('categories')->insertGetId(['name' => 'Equipment', 'category_code' => 'CE']);
        $supplier = DB::table('suppliers')->insertGetId(['name' => 'Supply']);
        foreach (['=Ward A', '+Ward B', 'Excluded'] as $i => $name) {
            $id = DB::table('items')->insertGetId(['category_id' => $category, 'code' => 'SKU-'.$i,
                'name' => $name, 'unit' => 'piece', 'expiry_tracked' => false, 'reorder_level' => 1, 'average_cost' => '1.234']);
            DB::table('stock_batches')->insert(['item_id' => $id, 'supplier_id' => $supplier,
                'received_on' => Inventory::today(), 'receipt_cost' => '1.234', 'remaining' => 1, 'quarantined' => $i === 0]);
        }
        $page = $this->get('/reports/stock?q=Ward')->assertOk();
        $sheet = $this->sheet('/reports/stock?q=Ward&export=xlsx', 'stock-summary');
        $this->assertSame('Davao MedCare Inventory System', $sheet->getCell('A1')->getValue());
        $this->assertStringContainsString('excel-staff', $sheet->getCell('A4')->getValue());
        $this->assertStringContainsString('Ward', $sheet->getCell('A5')->getValue());
        $this->assertSame('A8', $sheet->getFreezePane());
        $this->assertSame('A7:L9', $sheet->getAutoFilter()->getRange());
        foreach ([8, 9] as $n) {
            $this->assertContains($sheet->getCell("B$n")->getValue(), ['=Ward A', '+Ward B']);
            $this->assertSame(DataType::TYPE_STRING, $sheet->getCell("B$n")->getDataType());
            $this->assertSame(DataType::TYPE_NUMERIC, $sheet->getCell("J$n")->getDataType());
            $this->assertEquals(1.234, $sheet->getCell("J$n")->getValue());
            $out = $sheet->getCell("E$n")->getValue() == 0;
            $this->assertSame($out ? 'FCE3E2' : 'FFF1CF', $sheet->getStyle("A$n")->getFill()->getStartColor()->getRGB());
            if ($out) {
                $this->assertStringContainsString('unavailable', $sheet->getCell("L$n")->getValue());
            }
        }
        $this->assertEquals(2, $sheet->getCell('B10')->getValue());
        $this->assertEquals(2.47, $sheet->getCell('J10')->getValue());
        $this->assertEquals(round($page->viewData('total'), 2), $sheet->getCell('J10')->getValue());
        $audit = DB::table('activity_logs')->where('action', 'excel_export')->sole();
        $this->assertEquals($user->id, $audit->actor_id);
        $this->assertNotNull($audit->created_at);
        $this->assertSame(['report' => 'stock-summary', 'format' => 'xlsx', 'filters' => ['q' => 'Ward']], json_decode($audit->details, true));
    }

    public function test_activity_workbook_scopes_actors_and_other_reports_download_for_both_roles(): void
    {
        $staff = User::factory()->create(['name' => 'Own Staff']);
        $admin = User::factory()->create(['role' => 'admin', 'name' => 'Other Admin']);
        foreach ([$staff, $admin] as $user) {
            $this->actingAs($user);
            Inventory::audit('audit_fixture', 'users', $user->id, ['token' => 'private-token']);
        }
        foreach ([$staff, $admin] as $user) {
            $this->actingAs($user);
            $sheet = $this->sheet('/reports/activity?export=xlsx&q=audit_fixture', 'activity-log');
            $this->assertEquals($user === $staff ? 8 : 10, $sheet->getHighestDataRow());
            $this->assertSame($staff->name, $sheet->getCell('B8')->getValue());
            if ($user === $admin) {
                // The newest match is the staff export whose readable filters mention audit_fixture.
                $this->assertSame('Excel export', $sheet->getCell('C8')->getValue());
                $this->assertSame($admin->name, $sheet->getCell('B9')->getValue());
            }
            $this->assertSame(DataType::TYPE_NUMERIC, $sheet->getCell('A8')->getDataType());
            $this->assertStringNotContainsString('private-token', json_encode($sheet->toArray()));
            foreach (['/transactions/history' => 'transactions', '/transactions/adjustment-history' => 'stock-adjustments',
                '/reports/expiry' => 'expiry', '/reports/deliveries' => 'supplier-deliveries'] as $url => $report) {
                $this->assertSame(7, $this->sheet($url.'?export=xlsx', $report)->getHighestDataRow());
            }
        }
    }

    public function test_items_workbook_uses_catalog_filters_and_audits_the_export(): void
    {
        $this->get('/catalog/items?export=xlsx')->assertRedirect('/login');
        $category = DB::table('categories')->insertGetId(['name'=>'Equipment','category_code'=>'CE']);
        $supplier = DB::table('suppliers')->insertGetId(['name'=>'Supplier']);
        foreach (['=Tray','Unused'] as $name) {
            $id = DB::table('items')->insertGetId(['name'=>$name,'code'=>$name,'unit'=>'box','category_id'=>$category,
                'average_cost'=>'2.345678','expiry_tracked'=>false,'reorder_level'=>2]);
            if ($name === '=Tray') {
                DB::table('stock_batches')->insert(['item_id'=>$id,'supplier_id'=>$supplier,'received_on'=>Inventory::today(),
                    'remaining'=>2,'receipt_cost'=>2]);
            }
        }
        foreach (['admin','staff'] as $role) {
            $this->actingAs(User::factory()->create(['role'=>$role]));
            $sheet = $this->sheet('/catalog/items?export=xlsx&low=1&issue=FIFO','inventory-items');
            $this->assertSame('A8',$sheet->getFreezePane());
            $this->assertSame('=Tray',$sheet->getCell('B8')->getValue());
            $this->assertSame(DataType::TYPE_STRING,$sheet->getCell('B8')->getDataType());
            $this->assertSame(DataType::TYPE_NUMERIC,$sheet->getCell('J8')->getDataType());
            $this->assertEquals(4.69,$sheet->getCell('J9')->getValue());
            $this->assertDatabaseHas('activity_logs',['actor_id'=>auth()->id(),'action'=>'excel_export']);
        }
    }

    private function sheet(string $url, string $report): Worksheet
    {
        $response = $this->get($url)->assertOk()->assertDownload('medcare-'.$report.'-'.Inventory::today().'.xlsx')
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $file = tempnam(sys_get_temp_dir(), 'medcare-xlsx-');
        try {
            file_put_contents($file, $response->streamedContent());
            return IOFactory::createReader('Xlsx')->load($file)->getActiveSheet();
        } finally {
            unlink($file);
        }
    }
}
