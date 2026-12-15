<?php

namespace Tests\Feature;

use App\Http\Middleware\TrustRenderProxies;
use Database\Seeders\DeploymentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Hash, URL};
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class DeploymentReadinessTest extends TestCase
{
    use RefreshDatabase;

    public function test_production_seed_refuses_missing_or_short_passwords_without_partial_users(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        foreach ([[null,null],['short',Str::random(24)],[Str::random(24),'short']] as [$admin,$staff]) {
            config(['deployment.admin_password'=>$admin,'deployment.staff_password'=>$staff]);
            try { $this->app->make(DeploymentSeeder::class)->run(); $this->fail('Unsafe deployment seeding succeeded.'); }
            catch (RuntimeException $error) { $this->assertStringContainsString('12',$error->getMessage()); }
            $this->assertDatabaseCount('users',0);
        }
    }

    public function test_deployment_seed_hashes_two_roles_and_never_overwrites_nonempty_data(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        $admin = Str::random(24); $staff = Str::random(24);
        config(['deployment.admin_password'=>$admin,'deployment.staff_password'=>$staff]);
        $this->app->make(\Database\Seeders\DatabaseSeeder::class)->run();
        $users = DB::table('users')->orderBy('id')->get();
        $this->assertCount(2,$users);
        foreach ([['admin','admin',$admin],['staff','staff',$staff]] as [$name,$role,$password]) {
            $user = $users->firstWhere('username',$name);
            $this->assertSame($role,$user->role);
            $this->assertTrue(Hash::check($password,$user->password));
        }
        config(['deployment.admin_password'=>Str::random(24),'deployment.staff_password'=>Str::random(24)]);
        $this->app->make(DeploymentSeeder::class)->run();
        $this->assertTrue(hash_equals(hash('sha256',$users->toJson()),hash('sha256',DB::table('users')->orderBy('id')->get()->toJson())));
        $this->assertDatabaseCount('items',0);
    }

    public function test_deployment_seed_skips_an_existing_inventory_even_without_users(): void
    {
        DB::table('categories')->insert(['name'=>'Preserved','category_code'=>'KEEP']);
        $this->app->detectEnvironment(fn () => 'production');
        config(['deployment.admin_password'=>Str::random(24),'deployment.staff_password'=>Str::random(24)]);
        $this->app->make(DeploymentSeeder::class)->run();
        $this->assertDatabaseCount('users',0);
        $this->assertDatabaseHas('categories',['name'=>'Preserved']);
    }

    public function test_health_is_public_has_no_session_write_and_hides_connection_errors(): void
    {
        config(['session.driver'=>'database']);
        $before = DB::table('sessions')->count();
        $this->get('/health')->assertOk()->assertExactJson(['status'=>'ok']);
        $this->assertSame($before,DB::table('sessions')->count());
        $database = DB::getFacadeRoot();
        try {
            DB::shouldReceive('select')->with('SELECT 1')->once()->andThrow(new RuntimeException('private-connection-detail'));
            $this->get('/health')->assertStatus(503)->assertExactJson(['status'=>'unavailable'])->assertDontSee('private-connection-detail');
        } finally { DB::swap($database); }
    }

    public function test_production_proxy_and_https_generation_do_not_change_local_proxy_rules(): void
    {
        $middleware = new TrustRenderProxies;
        foreach (['local'=>false,'production'=>true] as $environment=>$secure) {
            $this->app->detectEnvironment(fn () => $environment);
            $request = Request::create('http://inventory.example.test/health','GET',server:[
                'REMOTE_ADDR'=>'10.0.0.2','HTTP_X_FORWARDED_PROTO'=>'https','HTTP_X_FORWARDED_PORT'=>'443',
            ]);
            $middleware->handle($request,fn () => response('ok'));
            $this->assertSame($secure,$request->isSecure());
        }
        config(['app.url'=>'https://inventory.example.test']);
        (new \App\Providers\AppServiceProvider($this->app))->boot();
        $this->assertSame('https://inventory.example.test/account',URL::to('/account'));
    }

    public function test_production_cookie_defaults_are_secure_http_only_and_lax(): void
    {
        $process = new \Symfony\Component\Process\Process([
            PHP_BINARY,'-r',
            'require "vendor/autoload.php"; new Illuminate\Foundation\Application(getcwd()); echo json_encode(require "config/session.php");',
        ],base_path(),['APP_ENV'=>'production','SESSION_SECURE_COOKIE'=>'false']);
        $process->mustRun();
        $session = json_decode($process->getOutput(),true,flags:JSON_THROW_ON_ERROR);
        $this->assertTrue($session['secure']);
        $this->assertTrue($session['http_only']);
        $this->assertSame('lax',$session['same_site']);
    }

    public function test_postgres_security_operations_are_noops_on_mariadb(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            $this->assertSame(0,DB::table('pg_class as c')->join('pg_namespace as n','n.oid','=','c.relnamespace')
                ->where('n.nspname','public')->where('c.relname','users')->where('c.relrowsecurity',false)->count());
            return;
        }
        DB::enableQueryLog(); DB::flushQueryLog();
        \App\PostgresCompatibility::apply();
        \App\PostgresRls::enable();
        $this->assertSame([],DB::getQueryLog()); DB::disableQueryLog();
    }
}
