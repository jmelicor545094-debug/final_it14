<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StockAdjustmentHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_inventory_staff_can_read_adjustments_without_a_grant_but_cannot_manage_them(): void
    {
        $staff = User::factory()->create();
        $admin = User::factory()->create(['role' => 'admin']);
        $adjustment = $this->transaction($admin, 'adjustment', 'ADJ-TEST');
        $archived = $this->transaction($admin, 'adjustment', 'ADJ-ARCHIVED', archived: true);
        $reversal = $this->transaction($admin, 'reversal', 'ADJ-REVERSAL', $archived);
        $receipt = $this->transaction($admin, 'in', 'STOCK-IN-TEST');
        $this->transaction($admin, 'reversal', 'STOCK-REVERSAL-TEST', $receipt);

        $this->get('/transactions/adjustment-history')->assertRedirect('/login');
        $this->actingAs($staff)->get('/transactions/history')->assertOk()->assertSee('Adjustment history');
        $this->get('/transactions/adjustment-history?view=all')->assertOk()->assertSee('Stock Adjustment History')
            ->assertSee('ADJ-TEST')->assertSee('ADJ-ARCHIVED')->assertSee('ADJ-REVERSAL')->assertSee('Archived')
            ->assertDontSee('STOCK-IN-TEST')->assertDontSee('STOCK-REVERSAL-TEST');
        $this->get('/transactions/adjustment-history?view=archived')->assertOk()->assertSee('ADJ-ARCHIVED')->assertDontSee('ADJ-TEST');
        $this->get('/transactions/history?type=adjustment')->assertOk()->assertSee('ADJ-TEST');
        $this->get("/transactions/$adjustment")->assertOk()->assertSee('ADJ-TEST')
            ->assertDontSee('Archive transaction')->assertDontSee('Reverse transaction');
        $this->get("/transactions/$reversal")->assertOk();
        $this->get('/adjustments')->assertForbidden();
        $this->post('/adjustments', [])->assertForbidden();
        $this->post("/transactions/$adjustment/archive", ['archived' => true])->assertForbidden();
        $this->post("/transactions/$adjustment/reverse", ['reason' => 'Unauthorized'])->assertForbidden();
        $this->delete("/transactions/$adjustment")->assertStatus(405);
        $this->assertDatabaseHas('inventory_transactions', ['id' => $adjustment, 'archived_at' => null]);
        $this->assertDatabaseCount('inventory_transactions', 5);
        $this->assertDatabaseCount('permission_grants', 0);

        $this->actingAs($admin)->get('/transactions/adjustment-history')->assertOk()->assertSee('ADJ-TEST');
        $this->get('/adjustments')->assertOk();
        $this->get("/transactions/$adjustment")->assertOk()->assertSee('Archive transaction')->assertSee('Reverse transaction');
    }

    public function test_legacy_requests_and_grants_remain_in_history_without_conveying_purchase_order_access(): void
    {
        $this->travelTo(Carbon::parse('2026-12-02 09:10:00', 'UTC'));
        $staff = User::factory()->create();
        $admin = User::factory()->create(['role' => 'admin']);
        $requestId = DB::table('permission_requests')->insertGetId([
            'requester_id' => $staff->id, 'reviewer_id' => $admin->id, 'request_type' => 'Additional system permission',
            'details' => 'Historical temporary adjustment request.', 'status' => 'approved',
            'permission' => 'view-stock-adjustment-records', 'duration_hours' => 48,
            'decision_note' => 'Historical approval note.', 'decided_at' => now('UTC'),
        ]);
        DB::table('permission_grants')->insert([
            'request_id' => $requestId, 'user_id' => $staff->id, 'approved_by' => $admin->id,
            'permission' => 'view-stock-adjustment-records', 'duration_hours' => 48,
            'approved_at' => now('UTC'), 'expires_at' => now('UTC')->addHours(48),
        ]);

        $this->actingAs($staff)->get('/permissions')->assertOk()->assertSee('Historical temporary adjustment request.')
            ->assertSee('Historical approval note.')->assertSee('Dec 4, 2026 17:10:00 PHT');
        $this->get('/orders/create')->assertForbidden();
        $this->travel(3)->days();
        $this->get('/transactions/adjustment-history')->assertOk();
        $this->actingAs($admin)->get('/permissions')->assertOk()->assertDontSee('Revoke access');
        $this->assertDatabaseHas('permission_grants', [
            'request_id' => $requestId, 'permission' => 'view-stock-adjustment-records',
            'expires_at' => '2026-12-04 09:10:00', 'revoked_at' => null,
        ]);
    }

    private function transaction(User $actor, string $type, string $reference, ?int $reverses = null, bool $archived = false): int
    {
        return DB::table('inventory_transactions')->insertGetId([
            'actor_id' => $actor->id, 'type' => $type, 'reference' => $reference,
            'posted_on' => '2026-12-02', 'reverses_id' => $reverses, 'archived_at' => $archived ? now() : null,
        ]);
    }
}
