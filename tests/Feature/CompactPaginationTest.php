<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CompactPaginationTest extends TestCase
{
    use RefreshDatabase;

    public function test_activity_pages_keep_filters_row_limits_and_friendly_action_tags(): void
    {
        $user = User::factory()->create(['role'=>'admin']);
        $this->actingAs($user);
        for ($i=0; $i<215; $i++) {
            DB::table('activity_logs')->insert(['actor_id'=>$user->id,'action'=>'login',
                'subject'=>'users','subject_id'=>$user->id,'created_at'=>'2026-12-10 01:00:00']);
        }
        $filters = ['from'=>'2026-12-10','to'=>'2026-12-10','actor'=>$user->id,'action'=>'login','per_page'=>10];
        $page = $this->get('/reports/activity?'.http_build_query($filters + ['page'=>5]))->assertOk()
            ->assertSee('Showing 41 to 50 of 215 records')->assertSee('Go to page')
            ->assertSee('Time (Manila)')->assertSee('aria-label="Action: Login"', false);
        $rows = $page->viewData('rows');
        parse_str(parse_url($rows->nextPageUrl(), PHP_URL_QUERY), $next);
        foreach ($filters as $key=>$value) {
            $this->assertEquals($value, $next[$key]);
        }
        $this->assertSame(6, (int) $next['page']);
        $this->get('/reports/activity?per_page=13')->assertSessionHasErrors('per_page');
        $this->get('/reports/activity?action=missing')->assertSee('No matching records')->assertSee('Reset');
    }

    public function test_page_window_first_last_empty_and_single_page_controls(): void
    {
        foreach ([1,5,14] as $current) {
            $rows = new LengthAwarePaginator(range(1,10), 140, 10, $current, ['path'=>'/reports/activity']);
            $html = $this->view('partials.pages', ['rows'=>$rows]);
            $html->assertSee('aria-label="Pagination"', false)->assertSee('Rows per page')
                ->assertSee('class="ellipsis"', false)->assertSee('aria-current="page"', false);
            foreach ([1,14] as $edge) {
                if ($edge !== $current) {
                    $html->assertSee('aria-label="Go to page '.$edge.'"', false);
                }
            }
        }
        foreach ([0,1] as $total) {
            $rows = new LengthAwarePaginator($total ? [1] : [], $total, 10, 1);
            $this->view('partials.pages',['rows'=>$rows])->assertSee('Rows per page')
                ->assertDontSee('class="ellipsis"', false)->assertSee('aria-disabled="true"', false);
        }
    }

    public function test_existing_lists_honour_the_row_limit_and_reject_unlisted_values(): void
    {
        $this->actingAs(User::factory()->create(['role'=>'admin']));
        foreach (['/transactions/history?view=all','/transactions/history?view=archived','/transactions/adjustment-history',
            '/catalog/items?sort=value&direction=desc','/catalog/categories','/catalog/suppliers',
            '/reports/deliveries','/reports/stock','/reports/expiry','/reports/suppliers',
            '/orders','/users','/permissions'] as $url) {
            $join = str_contains($url,'?') ? '&' : '?';
            $this->get($url.$join.'per_page=25')->assertOk()
                ->assertViewHas('rows', fn ($rows) => $rows->perPage() === 25);
            $this->get($url.$join.'per_page=11')->assertSessionHasErrors('per_page');
        }
    }
}
