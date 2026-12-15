<?php

namespace Tests\Feature;

use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PrintReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_reports_print_the_actor_applied_filters_and_footer_without_form_controls(): void
    {
        $this->actingAs(User::factory()->create(['name' => 'Test Clerk', 'role' => 'staff']));
        foreach (['stock','expiry','suppliers','deliveries','activity'] as $type) {
            $response = $this->get('/reports/'.$type.'?q=gauze')->assertOk()
                ->assertSee('Prepared by Test Clerk (Inventory Staff)')
                ->assertSee('Filters applied: Search = gauze')
                ->assertSee('Davao MedCare Inventory System - Confidential: internal use')
                ->assertDontSee('Document signatures');
            $doc = new DOMDocument();
            $doc->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
            $xpath = new DOMXPath($doc);
            $this->assertSame(0, $xpath->query('//*[contains(concat(" ", @class, " "), " print-only ")]//*[self::button or self::form or self::select or self::input]')->length);
        }
        $this->get('/reports/stock')->assertSee('Filters applied: None');
        $this->get('/transactions/history?view=archived')->assertSee('View = Archived')->assertDontSee('Document signatures');
        $this->get('/transactions/adjustment-history')->assertDontSee('Document signatures');
    }

    public function test_print_totals_use_signed_off_server_values_and_round_category_value_once(): void
    {
        $this->view('partials.movements', ['movements' => [
            ['label'=>'Mon','date'=>'2026-12-01','received'=>4,'issued'=>3],
            ['label'=>'Tue','date'=>'2026-12-02','received'=>5,'issued'=>1],
        ]])->assertSee('<th scope="row">Total units</th><td class="num">9</td><td class="num">4</td>', false);
        $this->view('partials.category-value', ['categoryValues' => [
            ['label'=>'A','value'=>'1.004','formatted'=>'₱1.00'],
            ['label'=>'B','value'=>'1.004','formatted'=>'₱1.00'],
        ]])->assertSee('Total inventory value')->assertSee('₱2.01');
    }
}
