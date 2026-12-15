<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ActivityLogPrivacyTest extends TestCase
{
    use RefreshDatabase;

    public function test_activity_is_scoped_to_the_signed_in_staff_member_even_with_filters(): void
    {
        $staff = User::factory()->create(['name' => 'Current Staff']);
        $other = User::factory()->create(['name' => 'Other Staff']);
        $admin = User::factory()->create(['name' => 'Audit Administrator', 'role' => 'admin']);
        $this->log($staff, 'stock_in');
        $this->log($staff, 'profile_updated');
        $this->log($other, 'stock_in');
        foreach (['stock_out', 'stock_adjustment', 'stock_reversal', 'expiry_cleanup'] as $action) {
            $this->log($admin, $action);
        }
        $this->log(null, 'expiry_cleanup');
        $transaction = DB::table('inventory_transactions')->insertGetId([
            'type' => 'out', 'reference' => 'AUDIT-ADMIN-ISSUE', 'actor_id' => $admin->id,
            'posted_on' => '2026-12-03', 'requester' => 'Ward',
        ]);

        $this->actingAs($staff)->get('/reports/activity')->assertOk()
            ->assertViewHas('rows', fn ($rows) => $rows->total() === 2)
            ->assertSee('Current Staff')->assertSee('Profile updated')
            ->assertDontSee('Other Staff')->assertDontSee('Audit Administrator')->assertDontSee('Expiry cleanup');
        $this->get('/reports/activity?q=stock_in&from=2026-12-03&to=2026-12-03&actor='.$other->id)->assertOk()
            ->assertViewHas('rows', fn ($rows) => $rows->total() === 1 && (int) $rows->first()->actor_id === $staff->id);
        $this->get('/reports/activity?q=Audit+Administrator')->assertOk()
            ->assertViewHas('rows', fn ($rows) => $rows->total() === 0);
        $this->get('/transactions/history')->assertOk()->assertSee('AUDIT-ADMIN-ISSUE');
        $this->get('/transactions/'.$transaction)->assertOk()->assertSee('AUDIT-ADMIN-ISSUE');

        $this->actingAs($admin)->get('/reports/activity')->assertOk()
            ->assertViewHas('rows', fn ($rows) => $rows->total() === 8)
            ->assertSee('Current Staff')->assertSee('Other Staff')->assertSee('Audit Administrator')->assertSee('Expiry cleanup');
        $this->get('/reports/activity?q=Other+Staff')->assertOk()
            ->assertViewHas('rows', fn ($rows) => $rows->total() === 1 && (int) $rows->first()->actor_id === $other->id);
    }

    private function log(?User $actor, string $action): void
    {
        DB::table('activity_logs')->insert([
            'actor_id' => $actor?->id, 'action' => $action, 'subject' => 'test record',
            'created_at' => '2026-12-03 09:00:00',
        ]);
    }
}
