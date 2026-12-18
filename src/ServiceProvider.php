<?php

namespace DreamFactory\Core\Alerts;

use DreamFactory\Core\Alerts\Handlers\AlertEventHandler;
use DreamFactory\Core\Alerts\Http\Controllers\AlertsController;
use DreamFactory\Core\Alerts\Http\Middleware\RequireSysAdmin;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider as BaseServiceProvider;

/**
 * df-alerts — barebones slice of the spec'd alerting package.
 *
 * Subscribes to the existing DF event system and routes matching events to a
 * delivery channel (rule-driven). MVP: RoleModified / ServiceModified events,
 * DB-backed channels/rules, webhook delivery, alert_log audit trail, and a
 * read+create admin API. Conditions/templates/digest + admin-UI builders are
 * the next layers (see docs/DF_ALERTS_SPEC.md).
 */
class ServiceProvider extends BaseServiceProvider
{
    public function register(): void
    {
        // PSR-4 autoload for this package (it's mounted, not composer-installed).
        spl_autoload_register(function (string $class): void {
            $prefix = 'DreamFactory\\Core\\Alerts\\';
            if (strncmp($class, $prefix, strlen($prefix)) === 0) {
                $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
                if (is_file($file)) {
                    require $file;
                }
            }
        });

        $this->mergeConfigFrom(__DIR__ . '/../config/alerts.php', 'alerts');

        // Register before the boot phase so these static routes are matched
        // ahead of DF's api/v2/{service} catch-all (same pattern as df-ai).
        $this->app->booting(function (): void {
            $this->registerInternalRoutes();
        });
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');
        Event::subscribe(new AlertEventHandler());

        // Capture old->new field diffs before save so alerts can report them.
        \DreamFactory\Core\Models\Role::updating(fn($m) => \DreamFactory\Core\Alerts\Support\DiffStash::capture($m));
        \DreamFactory\Core\Models\Service::updating(fn($m) => \DreamFactory\Core\Alerts\Support\DiffStash::capture($m));
    }

    private function registerInternalRoutes(): void
    {
        // System administrators only, like the admin UI screens these routes serve.
        Route::middleware(['df.auth_check', RequireSysAdmin::class])->group(function () {
            Route::get('_internal/alerts/log', [AlertsController::class, 'log']);
            Route::get('_internal/alerts/channels', [AlertsController::class, 'channels']);
            Route::get('_internal/alerts/rules', [AlertsController::class, 'rules']);
            Route::get('_internal/alerts/events', [AlertsController::class, 'events']);
            Route::post('_internal/alerts/rules', [AlertsController::class, 'storeRule']);
            Route::put('_internal/alerts/rules/{id}', [AlertsController::class, 'updateRule']);
            Route::delete('_internal/alerts/rules/{id}', [AlertsController::class, 'deleteRule']);
            Route::post('_internal/alerts/channels', [AlertsController::class, 'storeChannel']);
            Route::post('_internal/alerts/channels/{id}/test', [AlertsController::class, 'testChannel']);
        });
    }
}
