<?php

namespace Tests\Feature;

use App\{Navigation, Models\User};
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use LogicException;
use Tests\TestCase;

class NavigationOwnershipTest extends TestCase
{
    use RefreshDatabase;

    private function document(string $html): DOMXPath
    {
        $doc = new DOMDocument;
        @$doc->loadHTML($html);
        return new DOMXPath($doc);
    }

    public function test_each_page_has_one_home_and_one_active_pill_and_ribbon_link(): void
    {
        foreach (['admin','staff'] as $role) {
            $this->actingAs(User::factory()->create(['role'=>$role]));
            foreach ([
                '/'=>'Dashboard','/account'=>'Dashboard','/catalog/items'=>'Inventory',
                '/catalog/categories'=>'Inventory','/catalog/suppliers'=>'Inventory',
                '/catalog/items?low=1'=>'Monitoring',
                '/reports/expiry'=>'Monitoring','/reports/activity'=>'Monitoring','/permissions'=>'Monitoring',
                '/reports'=>'Reports','/reports/stock'=>'Reports','/reports/stock?status=low'=>'Reports',
                '/reports/suppliers'=>'Reports','/reports/deliveries'=>'Reports',
                '/stock/in'=>'Operations','/stock/out'=>'Operations','/transactions/history'=>'Operations',
                '/transactions/history?view=all'=>'Operations','/transactions/adjustment-history'=>'Operations',
            ] as $url=>$module) {
                $response = $this->withHeader('Referer',url('/reports/stock'))->get($url)->assertOk();
                $x = $this->document($response->getContent());
                $this->assertSame(1,$x->query('//*[@id="tab-'.$module.'" and @aria-current="page"]')->length,$url);
                $this->assertSame(1,$x->query('//*[@data-tab and @aria-current="page"]')->length,$url);
                $this->assertSame(1,$x->query('//*[@id="panel-'.$module.'" and not(@hidden)]')->length,$url);
                $this->assertSame(1,$x->query('//*[@id="panel-'.$module.'"]//a[@aria-current="page"]')->length,$url);
                $this->assertSame(0,$x->query('//*[@data-panel and @hidden]//a[@aria-current="page"]')->length,$url);
                $this->assertSame(0,$x->query('//*[@id="office-actions"]//input[@type="date"]')->length);
                if ($role === 'admin' && in_array($url,['/reports/stock','/permissions'],true)) {
                    $snapshot = $url === '/reports/stock' ? 'layout' : 'permissions';
                    file_put_contents(sys_get_temp_dir().'/medcare-navigation-'.$snapshot.'.html',$response->getContent());
                }
            }
        }
    }

    public function test_all_application_routes_are_assigned_and_ribbons_link_only_to_their_own_pages(): void
    {
        foreach (Route::getRoutes() as $route) {
            $identity = $route->getName() ?? $route->uri();
            if (in_array($identity,config('navigation.non_pages'),true)) continue;
            $binding = Navigation::binding($route);
            $this->assertNotEmpty($binding,$identity);
            if (is_array($binding) && isset($route->wheres[$binding['parameter']])) {
                $allowed = explode('|',preg_replace('/[^a-zA-Z0-9_|-]/','',$route->wheres[$binding['parameter']]));
                $mapped = array_keys($binding['pages']);
                sort($allowed); sort($mapped);
                $this->assertSame($allowed,$mapped,'Unmapped route parameter on '.$identity);
            }
        }
        foreach (['admin','staff'] as $role) {
            $actor = User::factory()->create(['role'=>$role]);
            $destinations = [];
            foreach (Navigation::tabs($actor) as $module=>$groups) {
                foreach ($groups as $links) foreach ($links as $path=>$link) {
                    $request = Request::create(url($path));
                    $route = app('router')->getRoutes()->match($request);
                    $request->setRouteResolver(fn () => $route);
                    $this->assertSame($module,Navigation::module($request),$path);
                    $this->assertArrayNotHasKey($path,$destinations);
                    $destinations[$path] = $module;
                }
            }
        }
        $cached = new \Illuminate\Routing\Route(['GET'],'account',fn () => 'test');
        $cached->name('generated::cache-only-name');
        $this->assertSame('account',Navigation::binding($cached));
        $unknown = Route::get('/navigation-unassigned-test',fn () => 'test');
        $this->expectException(LogicException::class);
        Navigation::binding($unknown);
    }

    public function test_combined_export_dates_live_in_a_dialog_while_real_page_filters_remain(): void
    {
        $this->actingAs(User::factory()->create(['role'=>'admin']));
        foreach (['stock','suppliers','deliveries','expiry','activity'] as $type) {
            $x = $this->document($this->get('/reports/'.$type)->assertOk()->getContent());
            $this->assertSame(1,$x->query('//a[@data-all-reports-open and @href="'.route('reports.export-all').'"]')->length);
            $this->assertSame(1,$x->query('//dialog[@id="all-reports-dialog"]//form[@data-all-reports-form]')->length);
            $this->assertSame(2,$x->query('//dialog[@id="all-reports-dialog"]//input[@type="date"]')->length);
            $this->assertSame(1,$x->query('//input[@id="all-reports-from" and @value="'.now('Asia/Manila')->subDays(29)->toDateString().'"]')->length);
            $this->assertSame(1,$x->query('//input[@id="all-reports-to" and @value="'.\App\Inventory::today().'"]')->length);
            $this->assertSame(0,$x->query('//*[@id="office-actions"]//input[@type="date"]')->length);
            $this->assertSame($type === 'stock' || $type === 'suppliers' ? 0 : 2,
                $x->query('//*[@id="main"]//form[contains(@class,"filter")]//input[@type="date"]')->length);
        }
        $this->from('/reports/stock')->get('/reports/export-all?from=2026-12-12&to=2026-12-01')->assertRedirect('/reports/stock')->assertSessionHasErrors('from');
        $this->get('/reports/export-all?from=2025-01-01&to=2026-12-01')->assertRedirect('/reports/stock')->assertSessionHasErrors('from');
        $this->get('/transactions?view=all')->assertRedirect();
        $this->get('/transactions/adjustments')->assertRedirect();
    }
}
