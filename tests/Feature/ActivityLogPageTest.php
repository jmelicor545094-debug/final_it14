<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ActivityLogPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_activity_page_summary_filters_staff_scope_and_html_escaping(): void
    {
        $admin = User::factory()->create(['role'=>'admin','name'=>'Admin One']);
        $staff = User::factory()->create(['role'=>'staff','name'=>'Staff One']);
        DB::table('activity_logs')->insert([
            ['actor_id'=>$admin->id,'action'=>'login','subject'=>'users','subject_id'=>$admin->id,'details'=>'[]','created_at'=>now()],
            ['actor_id'=>$staff->id,'action'=>'stock_adjustment','subject'=>'inventory_transactions','subject_id'=>999999,'details'=>json_encode(['notes'=>'<script>alert(1)</script>','reason'=>'Other','before_quantity'=>2,'after_quantity'=>1]),'created_at'=>now()],
            ['actor_id'=>$staff->id,'action'=>'excel_export','subject'=>'reports','subject_id'=>null,'details'=>json_encode(['report'=>'stock-summary','filters'=>[]]),'created_at'=>now()],
        ]);

        $this->actingAs($admin)->get('/reports/activity')->assertOk()
            ->assertSee('Activity log')->assertSee('Matching records')->assertSee('Sign-ins today')
            ->assertSee('Excel export')->assertSee('Adjustment')->assertSee('Rows per page');

        $this->actingAs($staff)->get('/reports/activity?actor='.$admin->id)->assertOk()
            ->assertSee('Staff One')->assertDontSee('Admin One')->assertDontSee('aria-label="Actor"', false)
            ->assertViewHas('rows', fn ($rows) => $rows->total() === 2 && $rows->every(fn ($row) => $row->actor_id == $staff->id));

        $this->actingAs($admin)->get('/reports/activity?q=script')->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
    }

    public function test_manila_day_boundaries_and_readable_search_share_the_same_visibility(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-12-10 00:05:00', 'Asia/Manila'));
        $staff = User::factory()->create();
        $admin = User::factory()->create(['role'=>'admin']);
        $category = DB::table('categories')->insertGetId(['name'=>'Medical consumables','category_code'=>'MC']);
        foreach ([
            [$staff,'login','2026-12-09 15:59:59',[]],
            [$staff,'login','2026-12-09 16:00:00',[]],
            [$admin,'login','2026-12-09 16:01:00',[]],
            [$staff,'excel_export','2026-12-09 16:02:00',['report'=>'inventory-items','format'=>'xlsx',
                'filters'=>['q'=>'gauze','category'=>$category,'apiKey'=>'sensitive-fixture']]],
        ] as [$actor,$action,$time,$details]) {
            DB::table('activity_logs')->insert(['actor_id'=>$actor->id,'action'=>$action,
                'subject'=>$action === 'login' ? 'users' : 'reports','details'=>json_encode($details),'created_at'=>$time]);
        }
        $page = $this->actingAs($staff)->get('/reports/activity?action=excel_export&q=category+Medical+consumables')->assertOk()
            ->assertSee('Exported Inventory items to Excel. Filters: search gauze, category Medical consumables.')
            ->assertDontSee('sensitive-fixture');
        $totals = $page->viewData('activitySummary');
        $this->assertEquals([1,2,1,1],[$totals->matching,$totals->today,$totals->signins,$totals->exports]);
        $this->get('/reports/activity?q=sensitive-fixture')->assertViewHas('rows', fn ($rows) => $rows->total() === 0);
        $this->actingAs($admin)->get('/reports/activity?from=2026-12-10&to=2026-12-10&q=Signed+in&actor='.$staff->id)
            ->assertViewHas('rows', fn ($rows) => $rows->total() === 1)
            ->assertViewHas('activitySummary', fn ($summary) => $summary->today == 3 && $summary->signins == 2);
    }

    public function test_activity_date_range_is_validated_and_pagination_is_whitelisted(): void
    {
        $admin = User::factory()->create(['role'=>'admin']);
        $this->actingAs($admin);
        $this->get('/reports/activity?from=2026-12-10&to=2026-12-01')->assertRedirect('/reports/activity')
            ->assertSessionHasErrors('to');
        $page = $this->get('/reports/activity?per_page=25')->assertOk();
        $page->assertSee('25')->assertSee('aria-label="Pagination"', false);
    }
}
