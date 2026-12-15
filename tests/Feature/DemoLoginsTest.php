<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Auth, DB, Hash};
use RuntimeException;
use Tests\TestCase;

class DemoLoginsTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeder_creates_hashed_demo_accounts_and_is_repeatable(): void
    {
        $this->seed(DemoSeeder::class);
        $ids = DB::table('users')->pluck('id', 'username')->all();
        foreach (['admin'=>'admin', 'staff'=>'staff'] as $username=>$role) {
            $user = User::where('username', $username)->firstOrFail();
            $this->assertSame($role, $user->role);
            $this->assertTrue(Hash::check($username, $user->password));
            $this->assertTrue($username !== $user->password);
        }
        $stock = DB::table('inventory_transactions')->count();
        $this->seed(DemoSeeder::class);
        $this->assertSame($ids, DB::table('users')->pluck('id', 'username')->all());
        $this->assertDatabaseCount('users', 2);
        $this->assertDatabaseCount('inventory_transactions', $stock);
    }

    public function test_short_demo_login_works_but_wrong_credentials_and_longer_password_policies_still_apply(): void
    {
        $this->seed(DemoSeeder::class);
        Auth::logout(); // The stock seeder temporarily authenticates its receipt author.
        $page = $this->get('/login')->assertOk()->assertSee('name="username"', false);
        $this->assertDoesNotMatchRegularExpression('/name="password"[^>]*minlength/', $page->getContent());
        foreach (['admin', 'staff'] as $username) {
            $this->post('/login', ['username'=>$username, 'password'=>'incorrect'])->assertSessionHasErrors('username');
            $this->assertGuest();
            $this->post('/login', ['username'=>$username, 'password'=>$username])->assertRedirect('/');
            $this->assertAuthenticatedAs(User::where('username', $username)->firstOrFail());
            if ($username === 'admin') $this->get('/users')->assertOk();
            else $this->get('/users')->assertForbidden();
            $this->post('/logout')->assertRedirect('/login');
        }
        $admin = User::where('username', 'admin')->firstOrFail();
        $this->actingAs($admin);
        $data = ['name'=>'New user','username'=>'new-user','email'=>'new@example.test',
            'role'=>'staff','active'=>'1','password'=>$admin->username];
        $this->post('/users', $data)->assertSessionHasErrors('password');
        $this->assertDatabaseMissing('users', ['username'=>'new-user']);
        $staff = User::where('username', 'staff')->firstOrFail();
        $this->post('/users/'.$staff->id, array_replace($data, [
            'name'=>$staff->name,'username'=>$staff->username,'email'=>$staff->email,
        ]))->assertSessionHasErrors('password');
        $this->post('/account/password', ['current_password'=>$admin->username,
            'password'=>$admin->username,'password_confirmation'=>$admin->username])->assertSessionHasErrors('password');
        $this->post('/logout');
        $this->post('/reset-password', ['token'=>'invalid-token','email'=>$admin->email,
            'password'=>$admin->username,'password_confirmation'=>$admin->username])->assertSessionHasErrors('password');
    }

    private function legacyAccounts(): array
    {
        $accounts = [];
        foreach (['admin', 'staff'] as $role) {
            $user = User::factory()->create(['username'=>'demo-'.$role,'role'=>$role]);
            DB::table('activity_logs')->insert(['actor_id'=>$user->id,'action'=>'login',
                'subject'=>'users','subject_id'=>$user->id,'created_at'=>now()]);
            DB::table('inventory_transactions')->insert(['actor_id'=>$user->id,'type'=>'out',
                'reference'=>'HISTORY-'.$role,'posted_on'=>now()->toDateString()]);
            $accounts[$role] = $user;
        }
        return $accounts;
    }

    public function test_command_defaults_to_dry_run_and_force_preserves_ids_roles_history_and_other_users(): void
    {
        $accounts = $this->legacyAccounts();
        $other = User::factory()->create(['username'=>'unrelated']);
        $otherBefore = DB::table('users')->find($other->id);
        DB::table('permission_requests')->insert(['requester_id'=>$accounts['staff']->id,
            'reviewer_id'=>$accounts['admin']->id,'request_type'=>'Create Purchase Orders',
            'details'=>'Existing request','status'=>'approved']);
        DB::table('sessions')->insert(['id'=>'existing-demo-session','user_id'=>$accounts['staff']->id,
            'payload'=>'existing-session','last_activity'=>time()]);
        $permissions = DB::table('permission_requests')->get()->toJson();
        $sessions = DB::table('sessions')->get()->toJson();
        $before = DB::table('users')->get()->toJson();
        $logs = DB::table('activity_logs')->get()->toJson();
        $transactions = DB::table('inventory_transactions')->get()->toJson();
        $this->artisan('medcare:set-demo-logins')->assertSuccessful();
        $this->assertTrue($before === DB::table('users')->get()->toJson(), 'Dry run changed a user.');
        $this->artisan('medcare:set-demo-logins', ['--force'=>true])->assertSuccessful();
        foreach ($accounts as $role=>$original) {
            $user = User::findOrFail($original->id);
            $this->assertSame($role, $user->username);
            $this->assertSame($role, $user->role);
            $this->assertTrue(Hash::check($role, $user->password));
            $this->assertSame($original->email, $user->email);
            $this->assertSame($original->active, $user->active);
            $this->assertSame($original->remember_token, $user->remember_token);
            $this->assertDatabaseHas('activity_logs', ['actor_id'=>$user->id,'subject_id'=>$user->id]);
        }
        $this->assertTrue($otherBefore == DB::table('users')->find($other->id), 'An unrelated user changed.');
        $this->assertTrue($logs === DB::table('activity_logs')->get()->toJson(), 'Audit history changed.');
        $this->assertTrue($transactions === DB::table('inventory_transactions')->get()->toJson(), 'Transactions changed.');
        $this->assertDatabaseCount('users', 3);
        $this->assertTrue($permissions === DB::table('permission_requests')->get()->toJson());
        $this->assertTrue($sessions === DB::table('sessions')->get()->toJson());
    }

    public function test_command_and_seeder_refuse_production_without_changes(): void
    {
        $this->legacyAccounts();
        $before = DB::table('users')->get()->toJson();
        $this->app->detectEnvironment(fn () => 'production');
        try {
            $this->artisan('medcare:set-demo-logins', ['--force'=>true])->assertFailed();
            try {
                (new DemoSeeder)->run();
                $this->fail('Production seeding must be refused.');
            } catch (RuntimeException $error) {
                $this->assertStringContainsString('local', $error->getMessage());
            }
        } finally {
            $this->app->detectEnvironment(fn () => 'testing');
        }
        $this->assertTrue($before === DB::table('users')->get()->toJson());
    }

    public function test_username_collision_or_wrong_role_refuses_the_entire_command(): void
    {
        $accounts = $this->legacyAccounts();
        $collision = User::factory()->create(['username'=>'STAFF']);
        $before = DB::table('users')->get()->toJson();
        $this->artisan('medcare:set-demo-logins')->assertFailed();
        $this->artisan('medcare:set-demo-logins', ['--force'=>true])->assertFailed();
        $this->assertTrue($before === DB::table('users')->get()->toJson());
        DB::table('users')->where('id', $collision->id)->update(['username'=>'unrelated']);
        DB::table('users')->where('id', $accounts['staff']->id)->update(['role'=>'admin']);
        $before = DB::table('users')->get()->toJson();
        $this->artisan('medcare:set-demo-logins', ['--force'=>true])->assertFailed();
        $this->assertTrue($before === DB::table('users')->get()->toJson());
    }

    public function test_seeder_does_not_overwrite_other_accounts_and_command_never_creates_missing_users(): void
    {
        User::factory()->create(['username'=>'admin']);
        $before = DB::table('users')->get()->toJson();
        $this->artisan('medcare:set-demo-logins', ['--force'=>true])->assertFailed();
        try {
            $this->seed(DemoSeeder::class);
            $this->fail('Existing unrelated users must be protected.');
        } catch (RuntimeException $error) {
            $this->assertNotSame('', $error->getMessage());
        }
        $this->assertTrue($before === DB::table('users')->get()->toJson());
    }

    public function test_a_failure_on_the_second_user_rolls_back_both_accounts(): void
    {
        $accounts = $this->legacyAccounts();
        $before = DB::table('users')->get()->toJson();
        Hash::shouldReceive('make')->once()->with('admin')->andReturn($accounts['admin']->password);
        Hash::shouldReceive('make')->once()->with('staff')->andThrow(new RuntimeException('Simulated hashing failure'));
        $this->artisan('medcare:set-demo-logins', ['--force'=>true])->assertFailed();
        $this->assertTrue($before === DB::table('users')->get()->toJson(), 'A partial credential update survived.');
    }

    public function test_the_existing_login_throttle_still_blocks_the_eleventh_attempt(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->post('/login', ['username'=>'unknown-account','password'=>'incorrect'])
                ->assertSessionHasErrors('username');
        }
        $this->post('/login', ['username'=>'unknown-account','password'=>'incorrect'])->assertStatus(429);
    }

}
