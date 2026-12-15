<?php

namespace Tests\Feature;

use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class RibbonDeduplicationTest extends TestCase
{
    use RefreshDatabase;

    private function document(string $html): DOMXPath
    {
        $document = new DOMDocument;
        @$document->loadHTML($html);
        return new DOMXPath($document);
    }

    private function control($node): array
    {
        $attributes = [];
        foreach ($node->attributes as $attribute) $attributes[$attribute->name] = $attribute->value;
        return ['tag'=>$node->nodeName,'text'=>trim(preg_replace('/\s+/u',' ',$node->textContent)),'attributes'=>$attributes];
    }

    public function test_every_ribbon_page_has_unique_destinations_labels_and_no_empty_groups_after_enhancement(): void
    {
        $admin = User::factory()->create(['role'=>'admin']);
        $category = DB::table('categories')->insertGetId(['name'=>'Medical','category_code'=>'MC']);
        $supplier = DB::table('suppliers')->insertGetId(['name'=>'Supplier']);
        $item = DB::table('items')->insertGetId(['name'=>'Tray','code'=>'TRAY','category_id'=>$category,'unit'=>'piece','expiry_tracked'=>false]);
        $batch = DB::table('stock_batches')->insertGetId(['item_id'=>$item,'supplier_id'=>$supplier,'remaining'=>10,'receipt_cost'=>2,'received_on'=>now()->toDateString()]);
        $order = DB::table('purchase_orders')->insertGetId(['reference'=>'PO-AUDIT','supplier_id'=>$supplier,'actor_id'=>$admin->id,'status'=>'ordered','created_at'=>now()]);
        DB::table('purchase_order_lines')->insert(['purchase_order_id'=>$order,'item_id'=>$item,'ordered'=>5,'received'=>0]);
        $receipts = [];
        foreach (['in','out','adjustment','reversal'] as $type) {
            $receipts[] = DB::table('inventory_transactions')->insertGetId(['reference'=>'AUDIT-'.$type,'type'=>$type,'posted_on'=>now()->toDateString(),'actor_id'=>$admin->id,'notes'=>'Audit fixture']);
        }
        $pages = [];
        foreach (['admin','staff'] as $role) {
            $actor = $role === 'admin' ? $admin : User::factory()->create(['role'=>'staff']);
            $this->actingAs($actor);
            $urls = ['/','/catalog/items','/catalog/categories','/catalog/suppliers','/stock/in','/stock/out',
                '/transactions/history','/transactions/history?view=archived','/transactions/history?view=all',
                '/transactions/adjustment-history','/transactions/adjustment-history?view=archived','/transactions/adjustment-history?view=all',
                '/reports','/reports/stock','/reports/stock?status=low','/reports/suppliers','/reports/deliveries','/reports/expiry','/reports/activity','/permissions','/account'];
            foreach ($receipts as $id) $urls[] = '/transactions/'.$id;
            if ($role === 'admin') {
                $urls = array_merge($urls,['/orders','/orders/create','/orders/'.$order,'/orders/'.$order.'/receive',
                    '/adjustments','/expiry/cleanup','/users','/users/edit','/users/edit/'.$admin->id]);
                foreach (['items'=>$item,'categories'=>$category,'suppliers'=>$supplier] as $type=>$id) {
                    $urls[] = '/catalog/'.$type.'/edit';
                    $urls[] = '/catalog/'.$type.'/edit/'.$id;
                }
            }
            $responses = [];
            foreach ($urls as $url) $responses[$url] = $this->get($url)->assertOk()->getContent();
            if ($role === 'admin') $responses['adjustment review'] = $this->post('/adjustments',[
                'batch_id'=>$batch,'direction'=>'increase','quantity'=>1,'reason'=>'physical_count',
            ])->assertOk()->getContent();
            foreach ($responses as $url=>$html) {
                $x = $this->document($html);
                $this->assertSame(1,$x->query('//*[@data-tab and @aria-current="page"]')->length,$role.' '.$url);
                $this->assertSame(1,$x->query('//*[@data-panel and not(@hidden)]')->length,$role.' '.$url);
                $this->assertSame(1,$x->query('//*[@data-panel and not(@hidden)]//a[@aria-current="page"]')->length,$role.' '.$url);
                $panels = [];
                foreach ($x->query('//*[@data-panel]') as $panel) {
                    $groups = [];
                    foreach ($x->query('./div[contains(concat(" ",@class," ")," ribbon-group ")]',$panel) as $group) {
                        $links = [];
                        foreach ($x->query('.//a[@href]',$group) as $link) $links[] = $this->control($link);
                        $groups[] = $links;
                    }
                    $panels[] = ['name'=>$panel->getAttribute('data-panel'),'current'=>!$panel->hasAttribute('hidden'),'groups'=>$groups];
                }
                $output = $actions = $body = [];
                foreach ($x->query('//*[@id="main"]//*[@data-print or @data-all-reports-open or (self::a and contains(@href,"export=xlsx"))]') as $node) $output[] = $this->control($node);
                foreach ($x->query('//*[@id="main"]//*[contains(concat(" ",@class," ")," page-header ")]//a[contains(concat(" ",@class," ")," button ") and not(contains(@href,"export=xlsx")) and not(@data-keep-in-header)]') as $node) $actions[] = $this->control($node);
                foreach ($x->query('//*[@id="main"]//a[@href]') as $node) $body[] = $this->control($node);
                $pages[] = compact('role','url','panels','output','actions','body');
            }
        }
        $file = tempnam(sys_get_temp_dir(),'ribbon-audit-');
        file_put_contents($file,json_encode($pages,JSON_THROW_ON_ERROR));
        $process = new Process(['node',base_path('tests/Fixtures/ribbon-audit.cjs'),$file],base_path());
        $process->setTimeout(60)->mustRun();
        $audit = json_decode($process->getOutput(),true,flags:JSON_THROW_ON_ERROR);
        file_put_contents(sys_get_temp_dir().'/medcare-ribbon-audit.json',json_encode($audit,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));
        $this->assertSame([],$audit['duplicates'],json_encode($audit['duplicates'],JSON_PRETTY_PRINT));
        $this->assertSame([],$audit['empty_groups']);
        $this->assertGreaterThanOrEqual(60,$audit['pages']);
    }

    public function test_section_builder_preserves_first_links_and_drops_empty_groups_without_merging_labels(): void
    {
        $groups = \App\RibbonLinks::groups([
            'Sections'=>['/orders/create'=>['Create purchase order','in']],
            'Actions'=>['/orders/create/'=>['Create purchase order','list']],
        ]);
        $this->assertSame(['Create purchase order','in'],$groups['Sections']['/orders/create']);
        $this->assertArrayNotHasKey('Actions',$groups);
        $this->assertSame(\App\RibbonLinks::destination('/reports/stock?status=low&q=tray'),
            \App\RibbonLinks::destination('/reports/stock?q=tray&status=low'));
        $distinct = \App\RibbonLinks::groups(['Links'=>['/stock/in'=>['Same label','in'],'/stock/out'=>['Same label','out']]]);
        $this->assertCount(2,$distinct['Links']);
    }

    public function test_purchase_order_creation_has_one_section_link_with_existing_authorization(): void
    {
        $this->actingAs(User::factory()->create(['role'=>'admin']));
        foreach (['/orders','/orders/create'] as $url) {
            $x = $this->document($this->get($url)->assertOk()->getContent());
            $this->assertSame(1,$x->query('//a[@href="'.url('/orders/create').'"]')->length);
            $this->assertSame(1,$x->query('//*[@id="panel-Operations"]//a[@href="'.url('/orders/create').'"]//use[@href="#office-in"]')->length);
            if ($url === '/orders/create') $this->assertSame(1,$x->query('//*[@id="panel-Operations"]//a[@href="'.url('/orders/create').'" and @aria-current="page"]')->length);
        }
        $this->actingAs(User::factory()->create(['role'=>'staff']));
        $x = $this->document($this->get('/stock/in')->assertOk()->getContent());
        $this->assertSame(0,$x->query('//a[@href="'.url('/orders/create').'"]')->length);
        $this->get('/orders/create')->assertForbidden();
        $this->get('/orders')->assertForbidden();
        $staff = auth()->user();
        $admin = User::factory()->create(['role'=>'admin']);
        $request = DB::table('permission_requests')->insertGetId(['requester_id'=>$staff->id,'reviewer_id'=>$admin->id,
            'request_type'=>\App\PermissionGrant::REQUEST_TYPE,'details'=>'Draft purchasing','status'=>'approved',
            'permission'=>\App\PermissionGrant::CREATE_PURCHASE_ORDERS]);
        DB::table('permission_grants')->insert(['request_id'=>$request,'user_id'=>$staff->id,
            'permission'=>\App\PermissionGrant::CREATE_PURCHASE_ORDERS,'approved_by'=>$admin->id,'approved_at'=>now()]);
        $x = $this->document($this->get('/orders/create')->assertOk()->getContent());
        $this->assertSame(1,$x->query('//a[@href="'.url('/orders/create').'"]')->length);
        $this->assertSame(0,$x->query('//a[@href="'.url('/orders').'"]')->length);
        $this->get('/orders')->assertForbidden();
    }
}
