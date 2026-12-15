<?php

namespace App\Providers;

use App\Models\User;
use App\PermissionGrant;
use App\NumberFormat;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        \Illuminate\Support\Facades\Auth::provider('medcare-eloquent',fn ($app,$config) =>
            new \App\CaseInsensitiveUserProvider($app['hash'],$config['model']));
        if ($this->app->environment('production')) {
            \Illuminate\Support\Facades\URL::forceRootUrl(config('app.url'));
            \Illuminate\Support\Facades\URL::forceScheme('https');
        }
        Gate::define('active', fn (User $user) => $user->active);
        Gate::define('admin', fn (User $user) => $user->active && $user->role === 'admin');
        Gate::define('staff', fn (User $user) => $user->active && $user->role === 'staff');
        Gate::define(PermissionGrant::VIEW_ADJUSTMENTS, fn (User $user) => $user->active && in_array($user->role, ['admin', 'staff'], true));
        Gate::define(PermissionGrant::CREATE_PURCHASE_ORDERS, [PermissionGrant::class, 'canCreatePurchaseOrders']);

        Blade::directive('money', function (string $expression) {
            return '<?php echo e(\App\NumberFormat::money('.$expression.')); ?>';
        });
        Blade::directive('qty', function (string $expression) {
            return '<?php echo e(\App\NumberFormat::qty('.$expression.')); ?>';
        });
    }
}
