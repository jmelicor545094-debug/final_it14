<?php

namespace Tests\Feature;

use App\AdjustmentReference;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class AdjustmentHistoryUpdateTest extends TestCase
{
    use RefreshDatabase;

    private function records(): array
    {
        $actor = User::factory()->create(['role'=>'admin']);
        $ids = [];
        foreach (['ACTIVE','ARCHIVED','REVERSAL'] as $index=>$name) {
            $ids[] = DB::table('inventory_transactions')->insertGetId([
                'actor_id'=>$actor->id,'type'=>$index === 2 ? 'reversal' : 'adjustment',
                'reference'=>'ADJ-'.$name,'posted_on'=>'2026-12-01',
                'archived_at'=>$index === 1 ? now() : null,
                'reverses_id'=>$index === 2 ? $ids[1] : null,
                'notes'=>$index === 0 ? 'Other - <script>unsafe</script>'.str_repeat(' long note',25) : 'Physical count correction',
            ]);
        }
        return [$actor,$ids];
    }

    public function test_views_counts_filters_redirects_and_permissions_preserve_the_old_sets(): void
    {
        [$admin,$ids] = $this->records();
        $this->get('/transactions/adjustment-history')->assertRedirect('/login');
        foreach ([$admin,User::factory()->create(['role'=>'staff'])] as $actor) {
            $this->actingAs($actor);
            foreach (['active'=>[$ids[0],$ids[2]],'archived'=>[$ids[1]],'all'=>$ids] as $view=>$expected) {
                $response = $this->get('/transactions/adjustment-history?view='.$view)->assertOk();
                $this->assertEqualsCanonicalizing($expected,$response->viewData('rows')->pluck('id')->all());
                $this->assertSame(['active'=>2,'archived'=>1,'all'=>3],$response->viewData('viewCounts'));
                $response->assertSee('Reason')->assertDontSee('<th>Supplier / requester</th>',false)
                    ->assertDontSee('Active adjustments')->assertDontSee('Archived adjustments');
            }
            $this->get('/transactions/adjustment-history?view=invalid')->assertOk()->assertViewHas('mode','active');
            foreach (['active','archived','all'] as $view) {
                $this->get('/transactions/adjustments?view='.$view.'&q=gauze&per_page=25')
                    ->assertRedirect('/transactions/adjustment-history?view='.$view.'&q=gauze&per_page=25');
            }
            $this->get('/transactions/adjustments')->assertRedirect('/transactions/adjustment-history?view=all');
            $response = $this->get('/transactions/adjustment-history?q=ADJ&per_page=25&actor='.$admin->id)->assertOk();
            $response->assertSee('per_page=25',false)->assertSee('actor='.$admin->id,false)->assertSee('aria-current="page"',false);
            if ($actor->role === 'staff') {
                $this->post('/transactions/'.$ids[0].'/archive',['archived'=>true])->assertForbidden();
                $this->post('/transactions/'.$ids[0].'/reverse',['reason'=>'No'])->assertForbidden();
            }
        }
    }

    public function test_reason_quantity_short_reference_search_print_and_full_excel_reference(): void
    {
        [$admin,$ids] = $this->records();
        $this->actingAs($admin);
        $long = 'ADJUSTMENT-01M8V7K9N2T1EKJEBE8Y7BBPFJ';
        DB::table('inventory_transactions')->where('id',$ids[0])->update(['reference'=>$long]);
        $category = DB::table('categories')->insertGetId(['name'=>'Test','category_code'=>'TEST']);
        $item = DB::table('items')->insertGetId(['category_id'=>$category,'name'=>'Gauze','code'=>'G','unit'=>'box','expiry_tracked'=>false]);
        $supplier = DB::table('suppliers')->insertGetId(['name'=>'Batch supplier']);
        $batch = DB::table('stock_batches')->insertGetId(['item_id'=>$item,'supplier_id'=>$supplier,
            'received_on'=>'2026-12-01','receipt_cost'=>1,'remaining'=>10]);
        foreach ($ids as $index=>$id) DB::table('transaction_lines')->insert([
            'inventory_transaction_id'=>$id,'item_id'=>$item,'stock_batch_id'=>$batch,
            'quantity'=>$index === 1 ? -2 : 2,'unit_cost'=>1,
        ]);
        $short = AdjustmentReference::display($long);
        $response = $this->get('/transactions/adjustment-history?view=all&print=1')->assertOk();
        $response->assertSee($short)->assertSee('title="'.$long.'"',false)
            ->assertSee('&lt;script&gt;unsafe&lt;/script&gt;',false)->assertDontSee('<script>unsafe</script>',false)
            ->assertSee('Increase')->assertSee('Decrease')->assertSee('Reversal')->assertSee('Quantity change')->assertSee('Show more');
        $this->get('/transactions/adjustment-history?q='.urlencode($short))->assertOk()
            ->assertViewHas('rows',fn ($rows) => $rows->total() === 1);
        $this->get('/transactions/'.$ids[0])->assertOk()->assertSee($long);
        $file = tmpfile();
        try {
            fwrite($file,$this->get('/transactions/adjustment-history?view=active&export=xlsx')->assertOk()->streamedContent());
            $book = IOFactory::load(stream_get_meta_data($file)['uri']);
            $sheet = $book->getActiveSheet();
            $this->assertSame('Details',$sheet->getCell('E7')->getValue());
            $this->assertContains($long,array_column(array_slice($sheet->toArray(null,false,false),7),0));
            $this->assertNotContains('ADJ-ARCHIVED',array_column(array_slice($sheet->toArray(),7),0));
            $book->disconnectWorksheets();
        } finally { fclose($file); }
        $this->assertDatabaseHas('activity_logs',['action'=>'excel_export','actor_id'=>$admin->id]);
    }

    public function test_reservations_are_sequential_abandoned_numbers_stay_consumed_and_old_records_stay_unchanged(): void
    {
        [$admin,$ids] = $this->records();
        $before = DB::table('inventory_transactions')->get()->toJson();
        $this->assertSame('ADJ-000001',app(AdjustmentReference::class)->reserve());
        $this->assertSame('ADJ-000002',app(AdjustmentReference::class)->reserve());
        DB::table('adjustment_reference_sequences')->where('id',1)->update(['last_number'=>999999]);
        $this->assertSame('ADJ-1000000',app(AdjustmentReference::class)->reserve());
        $this->assertTrue($before === DB::table('inventory_transactions')->get()->toJson());
    }

    public function test_two_independent_processes_reserve_different_numbers(): void
    {
        self::assertTestDatabase(DB::connection()->getDriverName(),DB::connection()->getDatabaseName());
        $before = DB::table('adjustment_reference_sequences')->where('id',1)->value('last_number');
        $processes = [];
        try {
            for ($i=0;$i<2;$i++) {
                $process = new \Symfony\Component\Process\Process([
                    PHP_BINARY,base_path('tests/Fixtures/reserve-adjustment.php'),
                ],base_path(),[
                    'APP_ENV'=>'testing','EXPECTED_TEST_DB_DRIVER'=>DB::connection()->getDriverName(),'DB_CONNECTION'=>DB::connection()->getDriverName(),
                    'DB_DATABASE'=>DB::connection()->getDatabaseName(),'DB_URL'=>'',
                    'DB_HOST'=>(string) DB::connection()->getConfig('host'),
                    'DB_PORT'=>(string) DB::connection()->getConfig('port'),
                    'DB_USERNAME'=>(string) DB::connection()->getConfig('username'),
                    'DB_PASSWORD'=>(string) DB::connection()->getConfig('password'),
                    'DB_SSLMODE'=>(string) (DB::connection()->getConfig('sslmode') ?? 'disable'),
                ]);
                $process->setTimeout(30);
                $process->start();
                $processes[] = $process;
            }
            $references = [];
            foreach ($processes as $process) {
                $this->assertSame(0,$process->wait(),$process->getErrorOutput());
                $references[] = trim($process->getOutput());
            }
            $this->assertCount(2,array_unique($references));
            foreach ($references as $reference) $this->assertMatchesRegularExpression('/^ADJ-[0-9]{6,}$/',$reference);
        } finally {
            foreach ($processes as $process) if ($process->isRunning()) $process->stop();
            // Child commits are outside RefreshDatabase's parent transaction. Restore only the guarded test counter.
            config(['database.connections.adjustment_counter_test'=>DB::connection()->getConfig()]);
            $cleanup = DB::connection('adjustment_counter_test');
            self::assertTestDatabase($cleanup->getDriverName(),\App\DatabaseDialect::databaseName($cleanup));
            $cleanup->table('adjustment_reference_sequences')->where('id',1)->update(['last_number'=>$before]);
            DB::purge('adjustment_counter_test');
        }
    }


    public function test_filters_pagination_and_selected_links_survive_switching(): void
    {
        [$admin] = $this->records();
        $this->actingAs($admin);
        for ($i=0;$i<25;$i++) DB::table('inventory_transactions')->insert([
            'actor_id'=>$admin->id,'type'=>'adjustment','reference'=>'PAGE-'.$i,'posted_on'=>'2026-12-01',
        ]);
        $response = $this->get('/transactions/adjustment-history?view=active&q=PAGE&from=2026-12-01&to=2026-12-01&type=adjustment&per_page=10&page=2')->assertOk();
        $this->assertSame(25,$response->viewData('rows')->total());
        $this->assertCount(10,$response->viewData('rows'));
        $this->assertSame(['active'=>25,'archived'=>0,'all'=>25],$response->viewData('viewCounts'));
        $dom = new \DOMDocument;
        @$dom->loadHTML($response->getContent());
        $xpath = new \DOMXPath($dom);
        $links = $xpath->query('//nav[@aria-label="Adjustment record view"]/a');
        $this->assertSame(3,$links->length);
        foreach ($links as $link) {
            parse_str(parse_url($link->getAttribute('href'),PHP_URL_QUERY),$query);
            $this->assertSame('PAGE',$query['q']);
            $this->assertSame('10',$query['per_page']);
            $this->assertSame('2',$query['page']);
            $this->assertSame('2026-12-01',$query['from']);
            $this->assertSame('adjustment',$query['type']);
        }
        $this->assertSame(1,$xpath->query('//nav[@aria-label="Adjustment record view"]/a[@aria-current="page"]')->length);
        $this->assertSame(1,$xpath->query('//*[@id="panel-Operations"]//a[contains(@href,"adjustment-history") and @aria-current="page"]')->length);
        $this->actingAs(User::factory()->create(['active'=>false]));
        $this->get('/transactions/adjustment-history?view=archived')->assertForbidden();
        $this->get('/transactions/adjustments?view=archived')->assertForbidden();
    }

}
