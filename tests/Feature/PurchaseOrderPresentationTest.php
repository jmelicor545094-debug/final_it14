<?php

namespace Tests\Feature;

use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PurchaseOrderPresentationTest extends TestCase
{
    use RefreshDatabase;

    private function order(string $status, int $received = 0): int
    {
        $category = DB::table('categories')->insertGetId(['name'=>'Category '.$status.$received,'category_code'=>'C'.DB::table('categories')->count()]);
        $item = DB::table('items')->insertGetId(['name'=>'Tray','code'=>'SKU-'.$category,'unit'=>'piece','expiry_tracked'=>false,'category_id'=>$category]);
        $supplier = DB::table('suppliers')->insertGetId(['name'=>'Medical supplier '.$category]);
        $id = DB::table('purchase_orders')->insertGetId(['supplier_id'=>$supplier,'actor_id'=>auth()->id(),
            'reference'=>'PO-'.$category,'status'=>$status,'created_at'=>'2026-12-10 20:00:00']);
        DB::table('purchase_order_lines')->insert(['purchase_order_id'=>$id,'item_id'=>$item,'ordered'=>1200,'received'=>$received]);
        return $id;
    }

    public function test_statuses_header_placement_dates_and_receiving_action(): void
    {
        $this->actingAs(User::factory()->create(['role'=>'admin']));
        foreach (['draft'=>'Draft','ordered'=>'Ordered','partial'=>'Partially received','received'=>'Received','cancelled'=>'Cancelled'] as $status=>$label) {
            $id = $this->order($status,$status === 'received' ? 1200 : ($status === 'partial' ? 200 : 0));
            $page = $this->get('/orders/'.$id)->assertOk()->assertSee('Purchase order PO-')
                ->assertSee('Medical supplier')->assertSee('2026-12-11')->assertSee('order-status-'.$status)
                ->assertSee('Order status: '.$label)->assertSee('1,200');
            $doc = new DOMDocument;
            @$doc->loadHTML($page->getContent());
            $xpath = new DOMXPath($doc);
            $this->assertSame(1,$xpath->query('//header[contains(@class,"purchase-order-header")]/following-sibling::section[1][contains(@class,"panel")]')->length);
            $this->assertSame(1,$xpath->query('//header[contains(@class,"purchase-order-header")]//span[contains(@class,"order-status")]')->length);
            $this->assertSame(0,$xpath->query('//section[contains(@class,"panel")][1]//span[contains(@class,"order-status")]')->length);
            $link = $xpath->query('//header//a[@data-keep-in-header]');
            $this->assertSame(in_array($status,['ordered','partial'],true) ? 1 : 0,$link->length);
            if ($link->length) {
                $this->assertSame(url('/orders/'.$id.'/receive'),$link->item(0)->getAttribute('href'));
                $this->assertSame(1,$xpath->query('//header//div[contains(@class,"no-print")]//a[@data-keep-in-header]')->length);
                $this->get('/orders/'.$id.'/receive')->assertOk();
            } else {
                $page->assertDontSee('Receive delivery');
                $this->get('/orders/'.$id.'/receive')->assertStatus(409);
            }
            if ($status === 'received') $page->assertSee('All items received');
            $this->get('/orders')->assertOk()->assertSee('order-status-'.$status)->assertSee($label);
        }
        // A fully fulfilled order cannot show the action even if its status is stale.
        $id = $this->order('ordered',1200);
        $this->get('/orders/'.$id)->assertOk()->assertDontSee('Receive delivery')->assertSee('All items received');
    }

    public function test_staff_cannot_open_order_details_or_receive_routes(): void
    {
        $this->actingAs(User::factory()->create(['role'=>'admin']));
        $id = $this->order('ordered');
        $data = $this->get('/orders/'.$id)->viewData();
        $this->actingAs(User::factory()->create(['role'=>'staff']));
        $this->get('/orders/'.$id)->assertForbidden();
        $this->get('/orders/'.$id.'/receive')->assertForbidden();
        $this->post('/orders/'.$id.'/receive',[])->assertForbidden();
        $this->view('order',$data)->assertDontSee('Receive delivery');
    }
}
