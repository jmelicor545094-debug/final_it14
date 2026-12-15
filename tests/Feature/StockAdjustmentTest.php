<?php

namespace Tests\Feature;

use App\Inventory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class StockAdjustmentTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private int $item;
    private int $supplier;
    private int $batch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($this->admin);
        $category = DB::table('categories')->insertGetId(['name' => 'Medical Supplies', 'category_code' => 'MC']);
        $this->supplier = DB::table('suppliers')->insertGetId(['name' => 'Test Supplier']);
        $this->item = DB::table('items')->insertGetId([
            'name' => 'Sterile gauze', 'code' => 'GAUZE-TEST', 'category_id' => $category,
            'unit' => 'box', 'expiry_tracked' => true,
        ]);
        $this->batch = $this->receive('GAUZE-LOT', now('Asia/Manila')->addMonth()->toDateString());
    }

    public function test_review_shows_the_batch_and_quantities_before_an_increase_or_decrease_is_posted(): void
    {
        $this->get('/adjustments')->assertOk()
            ->assertSee('Choose a direction')
            ->assertSee('Physical count correction')
            ->assertSee('data-balance="8"', false)
            ->assertSee('data-lot="GAUZE-LOT"', false);
        $review = $this->post('/adjustments', $this->adjustment())->assertOk()
            ->assertSee('Document signatures')->assertSeeInOrder(['Prepared by','Checked by','Approved by'])
            ->assertSee('data-confirm="Post this stock adjustment and update the batch balance?"', false)
            ->assertSee('Review stock adjustment')->assertSee('Sterile gauze')->assertSee('BATCH-'.$this->batch)
            ->assertSee('GAUZE-LOT')->assertSee('Current quantity')->assertSee('Resulting quantity')
            ->assertSee('Increase')->assertSee('>11<', false);
        $this->assertDatabaseCount('inventory_transactions', 1);
        $this->assertDatabaseHas('stock_batches', ['id' => $this->batch, 'remaining' => 8]);

        $this->confirm($review)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertDatabaseHas('stock_batches', ['id' => $this->batch, 'remaining' => 11]);
        $this->confirm($review)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertDatabaseCount('inventory_transactions', 2);
        $decrease = $this->adjustment(['direction' => 'decrease', 'quantity' => 2, 'reason' => 'damaged']);
        $review = $this->post('/adjustments', $decrease)->assertOk()->assertSee('>9<', false);
        $this->confirm($review)->assertSessionHasNoErrors()->assertRedirect();

        $this->assertDatabaseHas('stock_batches', ['id' => $this->batch, 'remaining' => 9]);
        $transactions = DB::table('inventory_transactions')->where('type', 'adjustment')->orderBy('id')->get();
        $this->assertCount(2, $transactions);
        $this->assertSame(['ADJ-000001','ADJ-000002'],$transactions->pluck('reference')->all());
        $this->assertDatabaseHas('transaction_lines', ['inventory_transaction_id' => $transactions[0]->id, 'stock_batch_id' => $this->batch, 'quantity' => 3]);
        $this->assertDatabaseHas('transaction_lines', ['inventory_transaction_id' => $transactions[1]->id, 'stock_batch_id' => $this->batch, 'quantity' => -2]);
        $receipt = DB::table('inventory_transactions')->where('type', 'in')->sole();
        $this->assertDatabaseHas('transaction_lines', ['inventory_transaction_id' => $receipt->id, 'stock_batch_id' => $this->batch, 'quantity' => 8]);

        $log = DB::table('activity_logs')->where('action', 'stock_adjustment')->where('subject_id', $transactions[1]->id)->sole();
        $this->assertEquals($this->admin->id, $log->actor_id);
        $this->assertNotNull($log->created_at);
        $details = json_decode($log->details, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('Damaged', $details['reason']);
        $this->assertSame(11, $details['before_quantity']);
        $this->assertSame(9, $details['after_quantity']);
        $this->get('/reports/activity?q=stock_adjustment')->assertOk()->assertSee('Damaged')->assertSee('BATCH-'.$this->batch);
    }

    public function test_invalid_adjustments_do_not_change_stock_or_write_ledger_records(): void
    {
        foreach ([
            [['quantity' => 0], 'quantity'],
            [['direction' => 'decrease', 'quantity' => 9], 'quantity'],
            [['direction' => ''], 'direction'],
            [['reason' => ''], 'reason'],
            [['reason' => 'expired', 'direction' => 'decrease'], 'reason'],
        ] as [$changes, $field]) {
            $this->post('/adjustments', $this->adjustment($changes))->assertSessionHasErrors($field);
        }
        $this->post('/adjustments', ['confirmation' => 'invalid'])->assertSessionHasErrors('confirmation');
        $this->assertDatabaseHas('stock_batches', ['id' => $this->batch, 'remaining' => 8]);
        $this->assertDatabaseCount('inventory_transactions', 1);
        $this->assertDatabaseMissing('activity_logs', ['action' => 'stock_adjustment']);
    }

    public function test_other_requires_an_explanation_before_an_adjustment_can_be_reviewed(): void
    {
        $other = $this->adjustment(['reason' => 'other']);
        foreach ([$other, $other + ['notes' => ''], $other + ['notes' => " \t\n"]] as $data) {
            $this->from('/adjustments')->post('/adjustments', $data)
                ->assertRedirect('/adjustments')
                ->assertSessionHasErrors(['notes' => 'Enter an explanation when you select Other.']);
        }
        $this->get('/adjustments')->assertOk()
            ->assertSee('Explanation (required)')
            ->assertSee('Describe why this adjustment is needed.');
        $this->assertDatabaseHas('stock_batches', ['id' => $this->batch, 'remaining' => 8]);
        $this->assertDatabaseMissing('inventory_transactions', ['type' => 'adjustment']);
        $this->assertDatabaseMissing('activity_logs', ['action' => 'stock_adjustment']);
    }

    public function test_other_explanation_is_saved_and_visible_in_adjustment_history(): void
    {
        $explanation = 'Three boxes returned from a training session.';
        $review = $this->post('/adjustments', $this->adjustment(['reason' => 'other', 'notes' => $explanation]))
            ->assertOk()->assertSee('Explanation')->assertSee($explanation);

        $this->confirm($review)->assertSessionHasNoErrors()->assertRedirect();
        $transaction = DB::table('inventory_transactions')->where('type', 'adjustment')->sole();
        $this->assertSame('Other - '.$explanation, $transaction->notes);
        $this->assertDatabaseHas('transaction_lines', [
            'inventory_transaction_id' => $transaction->id, 'stock_batch_id' => $this->batch, 'quantity' => 3,
        ]);
        $log = DB::table('activity_logs')->where('action', 'stock_adjustment')->where('subject_id', $transaction->id)->sole();
        $details = json_decode($log->details, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('Other', $details['reason']);
        $this->assertSame($explanation, $details['notes']);
        $this->get('/transactions/'.$transaction->id)->assertOk()->assertSee($explanation);
        $this->get('/reports/activity?q=stock_adjustment')->assertOk()->assertSee('Other')->assertSee($explanation);
    }

    public function test_stock_changes_after_review_require_another_confirmation(): void
    {
        $review = $this->post('/adjustments', $this->adjustment(['direction' => 'decrease', 'quantity' => 8]))->assertOk();
        $otherReview = $this->post('/adjustments', $this->adjustment(['direction' => 'decrease', 'quantity' => 1]))->assertOk();
        $this->confirm($otherReview)->assertSessionHasNoErrors()->assertRedirect();
        $this->confirm($review)->assertSessionHasErrors('quantity');
        $this->assertDatabaseHas('stock_batches', ['id' => $this->batch, 'remaining' => 7]);
        $this->assertDatabaseCount('inventory_transactions', 2);
    }

    public function test_expired_disposal_quarantines_the_batch_and_preserves_its_history(): void
    {
        $batch = $this->receive('EXPIRED-LOT', Inventory::today());
        $disposal = $this->adjustment(['batch_id' => $batch, 'direction' => 'decrease', 'reason' => 'expired']);
        $review = $this->post('/adjustments', $disposal)->assertOk()->assertSee('Expired');
        $this->confirm($review)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertDatabaseHas('stock_batches', ['id' => $batch, 'lot' => 'EXPIRED-LOT', 'remaining' => 5, 'quarantined' => true]);
        $this->assertEquals(8, Inventory::stock()->where('i.id', $this->item)->first()->available);
    }

    public function test_only_administrators_can_access_or_post_adjustments(): void
    {
        $review = $this->post('/adjustments', $this->adjustment())->assertOk();
        $this->actingAs(User::factory()->create())->get('/adjustments')->assertForbidden();
        $this->post('/adjustments', $this->adjustment())->assertForbidden();
        $this->confirm($review)->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->confirm($review)->assertSessionHasErrors('confirmation');
        $this->assertDatabaseCount('inventory_transactions', 1);
    }

    private function confirm(TestResponse $review): TestResponse
    {
        return $this->post('/adjustments', ['confirmation' => $review->viewData('confirmation')]);
    }

    private function receive(string $lot, string $expiry): int
    {
        $this->post('/stock/in', [
            'posted_on' => Inventory::today(), 'supplier_id' => $this->supplier,
            'lines' => [['item_id' => $this->item, 'quantity' => 8, 'unit_cost' => '15', 'lot' => $lot, 'expiry_date' => $expiry]],
        ])->assertSessionHasNoErrors()->assertRedirect();

        return DB::table('stock_batches')->where('lot', $lot)->sole()->id;
    }

    private function adjustment(array $changes = []): array
    {
        return array_replace([
            'batch_id' => $this->batch, 'direction' => 'increase', 'quantity' => 3, 'reason' => 'physical_count',
        ], $changes);
    }
}
