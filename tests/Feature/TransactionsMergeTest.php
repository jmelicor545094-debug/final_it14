<?php

namespace Tests\Feature;

use App\Models\User;
use App\PermissionGrant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Gate};
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class TransactionsMergeTest extends TestCase
{
    use RefreshDatabase;

    private function records(): array
    {
        $actor = User::factory()->create(['role'=>'admin']);
        $ids = [];
        foreach (['IN-A','OUT-ARCHIVED','REV-OUT','ADJ-ARCHIVED','REV-ADJ'] as $index=>$reference) {
            $ids[] = DB::table('inventory_transactions')->insertGetId([
                'actor_id'=>$actor->id,'reference'=>$reference,'posted_on'=>'2026-12-01',
                'type'=>['in','out','reversal','adjustment','reversal'][$index],
                'archived_at'=>in_array($index,[1,3],true) ? now() : null,
                'reverses_id'=>$index === 2 ? $ids[1] : ($index === 4 ? $ids[3] : null),
            ]);
        }
        return [$actor,$ids];
    }

    public function test_views_counts_old_urls_and_role_checks_preserve_records(): void
    {
        [$admin,$ids] = $this->records();
        $this->get('/transactions/history')->assertRedirect('/login');
        foreach ([$admin,User::factory()->create(['role'=>'staff'])] as $user) {
            $this->actingAs($user);
            foreach (['active'=>[$ids[0],$ids[2],$ids[4]],'archived'=>[$ids[1],$ids[3]],'all'=>$ids] as $view=>$expected) {
                $response = $this->get('/transactions/history?view='.$view)->assertOk();
                $this->assertEqualsCanonicalizing($expected,$response->viewData('rows')->pluck('id')->all());
                $this->assertSame(['active'=>3,'archived'=>2,'all'=>5],$response->viewData('viewCounts'));
                $response->assertSee('Transactions')->assertSee('Search posted stock movements and open printable records.')
                    ->assertDontSee('Active transactions')->assertDontSee('All transactions')->assertDontSee('Archived transactions');
                $this->get('/transactions?view='.$view.'&q=ward&per_page=25')
                    ->assertRedirect('/transactions/history?view='.$view.'&q=ward&per_page=25');
            }
            $this->get('/transactions')->assertRedirect('/transactions/history?view=active');
            $this->get('/transactions/history?view=invalid')->assertOk()->assertViewHas('mode','active');
            $this->get('/transactions/history')->assertOk()->assertViewHas('mode','active');
            if ($user->role === 'staff') {
                foreach ([true,false] as $archived) $this->post('/transactions/'.$ids[1].'/archive',['archived'=>$archived])->assertForbidden();
                $this->post('/transactions/'.$ids[0].'/reverse',['reason'=>'No'])->assertForbidden();
            }
        }
        $this->actingAs(User::factory()->create(['active'=>false]));
        $this->get('/transactions/history?view=all')->assertForbidden();
        $this->get('/transactions?view=archived')->assertForbidden();
        $this->assertDatabaseCount('inventory_transactions',5);
    }

    public function test_counts_follow_the_existing_adjustment_visibility_gate(): void
    {
        [$admin,$ids] = $this->records();
        Gate::define(PermissionGrant::VIEW_ADJUSTMENTS,fn ($user) => $user->role === 'admin');
        $this->actingAs(User::factory()->create(['role'=>'staff']));
        $response = $this->get('/transactions/history?view=all')->assertOk();
        $this->assertSame(['active'=>2,'archived'=>1,'all'=>3],$response->viewData('viewCounts'));
        $this->assertEqualsCanonicalizing(array_slice($ids,0,3),$response->viewData('rows')->pluck('id')->all());
        $this->get('/transactions/history?type=adjustment')->assertForbidden();
    }

    public function test_shared_switch_filters_pagination_ribbon_print_and_excel(): void
    {
        [$admin,$ids] = $this->records();
        $this->actingAs($admin);
        for ($i=0;$i<25;$i++) DB::table('inventory_transactions')->insert([
            'actor_id'=>$admin->id,'type'=>'out','reference'=>'WARD-'.$i,'requester'=>'Ward',
            'posted_on'=>'2026-12-02','archived_at'=>$i === 0 ? now() : null,
        ]);
        $response = $this->get('/transactions/history?view=all&q=WARD&type=out&from=2026-12-02&to=2026-12-02&per_page=10&page=2')->assertOk();
        $this->assertCount(10,$response->viewData('rows'));
        $this->assertSame(25,$response->viewData('rows')->total());
        $this->assertSame(['active'=>24,'archived'=>1,'all'=>25],$response->viewData('viewCounts'));
        $dom = new \DOMDocument;
        @$dom->loadHTML($response->getContent());
        $xpath = new \DOMXPath($dom);
        $links = $xpath->query('//nav[@aria-label="Transaction record view"]/a');
        $this->assertSame(3,$links->length);
        foreach ($links as $link) {
            parse_str(parse_url($link->getAttribute('href'),PHP_URL_QUERY),$query);
            $this->assertSame('WARD',$query['q']);
            $this->assertSame('2',$query['page']);
            $this->assertSame('10',$query['per_page']);
            $this->assertSame('out',$query['type']);
        }
        $this->assertSame(1,$xpath->query('//*[@id="panel-Operations"]//a[normalize-space(.)="Transactions" and @aria-current="page"]')->length);
        $this->assertSame(1,$xpath->query('//nav[@aria-label="Transaction record view"]/a[@aria-current="page"]')->length);
        $this->get('/transactions/history?view=archived&print=1')->assertOk()->assertSee('View = Archived');
        $file = tmpfile();
        try {
            fwrite($file,$this->get('/transactions/history?view=archived&q=WARD&export=xlsx')->assertOk()->streamedContent());
            $book = IOFactory::load(stream_get_meta_data($file)['uri']);
            $sheet = $book->getActiveSheet();
            $this->assertSame('WARD-0',$sheet->getCell('A8')->getValue());
            $this->assertSame(8,$sheet->getHighestDataRow());
            $this->assertStringContainsString('View = archived',$sheet->getCell('A5')->getValue());
            $book->disconnectWorksheets();
        } finally { fclose($file); }
        $this->assertDatabaseHas('activity_logs',['actor_id'=>$admin->id,'action'=>'excel_export']);
    }
}
