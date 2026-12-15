<?php

namespace Tests\Feature;

use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RibbonNavigationTest extends TestCase
{
    use RefreshDatabase;

    private function page(string $url): DOMXPath
    {
        $html = $this->get($url)->assertOk()->getContent();
        $doc = new DOMDocument;
        @$doc->loadHTML($html);
        return new DOMXPath($doc);
    }

    public function test_all_modules_have_one_section_navigation_and_one_search_field(): void
    {
        foreach (['admin','staff'] as $role) {
            $this->actingAs(User::factory()->create(['role'=>$role]));
            $pages = ['/','/catalog/items','/catalog/categories','/catalog/suppliers','/stock/in','/stock/out',
                '/transactions/history','/transactions/history?view=all','/transactions/history?view=archived','/transactions/adjustment-history',
                '/reports/stock','/reports/suppliers','/reports/deliveries','/reports/expiry','/reports/activity',
                '/permissions','/account'];
            if ($role === 'admin') $pages = array_merge($pages,['/orders','/orders/create','/users','/adjustments']);
            foreach ($pages as $url) {
                $x = $this->page($url);
                $this->assertSame(0,$x->query('//*[@id="main"]//*[contains(concat(" ",@class," ")," tabs ")]')->length,$url);
                $this->assertLessThanOrEqual(1,$x->query('//input[@name="q"]')->length,$url);
                $this->assertSame(0,$x->query('//*[contains(concat(" ",@class," ")," formula-bar ")]//input')->length);
                $this->assertSame(0,$x->query('//*[@id="office-actions"]//button[normalize-space(.)="Filters"]')->length);
            }
        }
    }

    public function test_sections_are_reachable_and_role_visibility_matches_existing_routes(): void
    {
        foreach (['admin','staff'] as $role) {
            $this->actingAs(User::factory()->create(['role'=>$role]));
            $x = $this->page('/catalog/items');
            foreach (['/catalog/items','/catalog/categories','/catalog/suppliers'] as $path) {
                $this->assertSame(1,$x->query('//*[@id="panel-Inventory"]//a[@href="'.url($path).'"]')->length);
            }
            foreach (['/reports/stock','/reports/suppliers','/reports/deliveries'] as $path) {
                $this->assertSame(1,$x->query('//*[@id="panel-Reports"]//a[@href="'.url($path).'"]')->length);
            }
            foreach (['/reports/expiry','/catalog/items?low=1','/reports/activity','/permissions'] as $path) {
                $this->assertSame(1,$x->query('//*[@id="panel-Monitoring"]//a[@href="'.url($path).'"]')->length);
            }
            $this->assertSame($role === 'admin' ? 1 : 0,$x->query('//*[@id="panel-Administration"]')->length);
            foreach (['/orders','/orders/create','/adjustments'] as $path) {
                $this->assertSame($role === 'admin' ? 1 : 0,$x->query('//*[@id="panel-Operations"]//a[@href="'.url($path).'"]')->length);
            }
        }
    }

    public function test_active_states_include_transaction_query_parameters_and_catalog_edit_pages(): void
    {
        $this->actingAs(User::factory()->create(['role'=>'admin']));
        foreach ([
            ['/','Dashboard','/'],
            ['/catalog/items','Inventory','/catalog/items'],
            ['/catalog/categories/edit','Inventory','/catalog/categories'],
            ['/reports/stock','Reports','/reports/stock'],
            ['/reports/activity','Monitoring','/reports/activity'],
            ['/transactions/history?view=archived','Operations','/transactions/history'],
            ['/transactions/history?view=all','Operations','/transactions/history'],
            ['/transactions/adjustment-history','Operations','/transactions/adjustment-history'],
            ['/users','Administration','/users'],
            ['/permissions','Monitoring','/permissions'],
        ] as [$url,$panel,$target]) {
            $x = $this->page($url);
            $this->assertSame(1,$x->query('//*[@id="panel-'.$panel.'"]//a[@href="'.url($target).'" and @aria-current="page"]')->length,$url);
            $this->assertSame(1,$x->query('//*[@id="panel-'.$panel.'"]//a[@aria-current="page"]')->length,$url);
        }
    }
}
