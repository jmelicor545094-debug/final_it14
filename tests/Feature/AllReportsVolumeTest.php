<?php

namespace Tests\Feature;

use App\AllReportsExport;
use App\Inventory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AllReportsVolumeTest extends TestCase
{
    use RefreshDatabase;

    public function test_fifty_thousand_transactions_and_activity_rows_use_bounded_chunks(): void
    {
        // TestCase checks the configured schema AND the driver-specific actual database before RefreshDatabase.
        self::assertTestDatabase(DB::connection()->getDriverName(),\App\DatabaseDialect::databaseName());
        $this->assertSame(DB::connection()->getDatabaseName(),\App\DatabaseDialect::databaseName());
        $this->actingAs(User::factory()->create(['role'=>'admin']));
        $date = Inventory::today();
        for ($offset=0;$offset<50001;$offset+=500) {
            $activity = [];
            $transactions = [];
            for ($i=$offset;$i<min($offset+500,50001);$i++) {
                $activity[] = ['actor_id'=>auth()->id(),'action'=>'login','subject'=>'users','subject_id'=>auth()->id(),
                    'created_at'=>now()];
                $transactions[] = ['actor_id'=>auth()->id(),'type'=>'out','reference'=>'VOLUME-'.$i,
                    'requester'=>'Stockroom','posted_on'=>$date];
            }
            DB::table('activity_logs')->insert($activity);
            DB::table('inventory_transactions')->insert($transactions);
        }
        $exporter = new AllReportsExport;
        $this->app->instance(AllReportsExport::class,$exporter);
        if (function_exists('memory_reset_peak_usage')) memory_reset_peak_usage();
        $response = $this->get('/reports/export-all')->assertOk()->assertDownload();
        $file = tmpfile();
        try {
            fwrite($file,$response->streamedContent());
            $zip = new \ZipArchive;
            $this->assertTrue($zip->open(stream_get_meta_data($file)['uri']));
            $sheet = $zip->getFromName('xl/worksheets/sheet3.xml');
            $this->assertStringContainsString('r="A50008"',$sheet);
            $shared = $zip->getFromName('xl/sharedStrings.xml');
            $this->assertStringContainsString('Showing the first 50,000 of 50,001 rows',$shared);
            $this->assertStringContainsString('Summary',$zip->getFromName('xl/workbook.xml'));
            $zip->close();
        } finally {
            fclose($file);
        }
        $this->assertLessThan(850,$exporter->metrics['queries']);
        $this->assertLessThan(512*1024*1024,$exporter->metrics['worker_peak_memory_bytes']);
        $this->assertDatabaseCount('activity_logs',50002);
        fwrite(STDERR,'ALL_REPORTS_VOLUME '.json_encode($exporter->metrics).PHP_EOL);
    }
}
