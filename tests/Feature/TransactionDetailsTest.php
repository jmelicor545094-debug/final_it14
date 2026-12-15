<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\{IOFactory, Cell\DataType};
use Tests\TestCase;

class TransactionDetailsTest extends TestCase
{
    use RefreshDatabase;

    private function records(): array
    {
        $actor = User::factory()->create(['role'=>'admin']);
        $supplier = DB::table('suppliers')->insertGetId(['name'=>'Source-supplier']);
        $category = DB::table('categories')->insertGetId(['name'=>'Supplies','category_code'=>'MC']);
        $item = DB::table('items')->insertGetId(['name'=>'Gauze','code'=>'PARTY-G','unit'=>'box','category_id'=>$category,'expiry_tracked'=>false]);
        $batch = DB::table('stock_batches')->insertGetId(['item_id'=>$item,'supplier_id'=>$supplier,'received_on'=>'2026-12-01','receipt_cost'=>1,'remaining'=>7]);
        $ids = [];
        foreach (['in','out','adjustment','reversal','out'] as $index=>$type) {
            $ids[] = DB::table('inventory_transactions')->insertGetId([
                'actor_id'=>$actor->id,'supplier_id'=>$supplier,'type'=>$type,'reference'=>'PARTY-'.$index,
                'posted_on'=>'2026-12-01','requester'=>$index === 1 ? 'Clinic recipient' : null,
                'notes'=>$index === 2 ? 'Damaged - <script>unsafe()</script>'.str_repeat(' note',40) : ($type === 'reversal' ? 'Reversal explanation' : null),
                'reverses_id'=>$type === 'reversal' ? $ids[1] : null,
            ]);
            DB::table('transaction_lines')->insert(['inventory_transaction_id'=>$ids[$index],'item_id'=>$item,
                'stock_batch_id'=>$batch,'quantity'=>[10,-1,-2,1,-1][$index],'unit_cost'=>1]);
        }
        return [$actor,$supplier,$ids];
    }

    private function details(string $html, string $reference): string
    {
        $doc = new \DOMDocument;
        @$doc->loadHTML($html);
        $xpath = new \DOMXPath($doc);
        $node = $xpath->query('//tr[.//a[@title="'.$reference.'"]]/td[contains(@class,"transaction-party")]')->item(0);
        $this->assertNotNull($node);
        return $node->textContent;
    }

    public function test_type_labels_receipts_history_and_print_are_escaped_and_consistent_for_both_roles(): void
    {
        [$admin,$supplier,$ids] = $this->records();
        foreach ([$admin,User::factory()->create(['role'=>'staff'])] as $actor) {
            $this->actingAs($actor);
            $page = $this->get('/transactions/history?view=all&print=1')->assertOk()->assertSee('<th>Details</th>',false)
                ->assertSee('Reference, name or reason')->assertSee('Supplier (stock-in)')
                ->assertSee('Details: From / To / Reason / Reverses')->assertDontSee('<script>unsafe()</script>',false);
            $this->assertStringContainsString('From:', $this->details($page->getContent(),'PARTY-0'));
            $this->assertStringContainsString('Source-supplier', $this->details($page->getContent(),'PARTY-0'));
            $this->assertStringContainsString('To:', $this->details($page->getContent(),'PARTY-1'));
            $this->assertStringContainsString('Clinic recipient', $this->details($page->getContent(),'PARTY-1'));
            $adjustment = $this->details($page->getContent(),'PARTY-2');
            $this->assertStringContainsString('Reason:',$adjustment);
            $this->assertStringContainsString('Damaged',$adjustment);
            $this->assertStringContainsString('Show more',$adjustment);
            $this->assertStringNotContainsString('Source-supplier',$adjustment);
            $this->assertStringContainsString('Reverses:',$this->details($page->getContent(),'PARTY-3'));
            $this->assertStringContainsString('PARTY-1',$this->details($page->getContent(),'PARTY-3'));
            $this->assertSame('-',trim($this->details($page->getContent(),'PARTY-4')));
            $this->get('/transactions/adjustment-history?view=all&print=1')->assertOk()->assertSee('Reason:')
                ->assertDontSee('Source-supplier')->assertSee('Details: From / To / Reason / Reverses');
            $this->get('/transactions/'.$ids[2])->assertOk()->assertSee('Reason:')->assertSee('Damaged')
                ->assertDontSee('Source-supplier')->assertDontSee('<script>unsafe()</script>',false);
            $this->get('/transactions/'.$ids[0])->assertOk()->assertSee('From:')->assertSee('Source-supplier');
            $this->get('/transactions/'.$ids[1])->assertOk()->assertSee('To:')->assertSee('Clinic recipient')->assertDontSee('Source-supplier');
            $this->get('/transactions/'.$ids[3])->assertOk()->assertSee('Reverses:')->assertSee('PARTY-1')->assertDontSee('Source-supplier');
        }
        $unknown = \App\TransactionParty::describe((object) ['type'=>'unknown','supplier'=>'Must not be used']);
        $this->assertNull($unknown['value']);
    }

    public function test_supplier_filter_is_stock_in_only_and_search_includes_visible_names_and_reasons(): void
    {
        [$admin,$supplier,$ids] = $this->records();
        $this->actingAs($admin);
        $page = $this->get('/transactions/history?view=all&supplier='.$supplier)->assertOk();
        $this->assertSame([$ids[0]],$page->viewData('rows')->pluck('id')->all());
        $this->get('/transactions/history?view=all&supplier='.$supplier.'&type=out')->assertOk()
            ->assertViewHas('rows',fn ($rows) => $rows->isEmpty());
        $this->get('/transactions/adjustment-history?view=all&supplier='.$supplier)->assertOk()
            ->assertViewHas('rows',fn ($rows) => $rows->isEmpty());
        foreach (['Damaged'=>$ids[2],'Clinic recipient'=>$ids[1],'Source-supplier'=>$ids[0]] as $term=>$id) {
            $response = $this->get('/transactions/history?view=all&q='.urlencode($term))->assertOk();
            $this->assertSame([$id],$response->viewData('rows')->pluck('id')->all());
        }
    }

    public function test_both_excel_exports_use_literal_typed_details_and_do_not_rewrite_records(): void
    {
        [$admin,$supplier,$ids] = $this->records();
        $this->actingAs($admin);
        $before = [];
        foreach (['inventory_transactions','transaction_lines','stock_batches'] as $table) $before[$table] = DB::table($table)->get()->toJson();
        foreach (['/transactions/history'=>'D','/transactions/adjustment-history'=>'E'] as $path=>$column) {
            $file = tmpfile();
            try {
                fwrite($file,$this->get($path.'?view=all&export=xlsx'.($column === 'E' ? '&q=PARTY-2' : ''))->assertOk()->streamedContent());
                $book = IOFactory::load(stream_get_meta_data($file)['uri']);
                $sheet = $book->getActiveSheet();
                $this->assertSame('Details',$sheet->getCell($column.'7')->getValue());
                $rows = array_slice($sheet->toArray(null,false,false),7);
                $byReference = array_column($rows,null,0);
                $line = 8 + array_search('PARTY-2',array_column($rows,0),true);
                $this->assertSame(DataType::TYPE_STRING,$sheet->getCell($column.$line)->getDataType());
                $this->assertStringStartsWith('Reason: Damaged',$sheet->getCell($column.$line)->getValue());
                $this->assertStringNotContainsString('Source-supplier',$sheet->getCell($column.$line)->getValue());
                if ($column === 'D') {
                    $this->assertSame('From: Source-supplier',$byReference['PARTY-0'][3]);
                    $this->assertSame('To: Clinic recipient',$byReference['PARTY-1'][3]);
                    $this->assertSame('Reverses: PARTY-1',$byReference['PARTY-3'][3]);
                    $this->assertSame('-',$byReference['PARTY-4'][3]);
                    $this->assertSame(DataType::TYPE_NUMERIC,$sheet->getCell('C8')->getDataType());
                }
                $book->disconnectWorksheets();
            } finally { fclose($file); }
        }
        $this->get('/transactions/history?view=all')->assertOk();
        foreach ($before as $table=>$snapshot) $this->assertTrue($snapshot === DB::table($table)->get()->toJson(),$table.' changed');
        $this->assertSame(2,DB::table('activity_logs')->where('action','excel_export')->count());
        DB::table('inventory_transactions')->where('id',$ids[2])->update(['notes'=>null]);
        $this->assertSame('-',\App\TransactionParty::text(DB::table('inventory_transactions')->find($ids[2])));
    }
}
