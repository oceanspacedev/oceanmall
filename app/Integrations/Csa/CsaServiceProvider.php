<?php

declare(strict_types=1);

namespace App\Integrations\Csa;

use App\Integrations\Csa\Console\CsaStatusCommand;
use App\Integrations\Csa\Console\CsaSyncPendingCommand;
use App\Integrations\Csa\Listeners\QueueCsaCancelOnOrderCancelled;
use App\Integrations\Csa\Listeners\QueueCsaSyncOnOrderCompleted;
use App\Integrations\Csa\Listeners\QueueCsaSyncOnOrderCreated;
use App\Integrations\Csa\Listeners\QueueCsaSyncOnOrderPaid;
use App\Integrations\Csa\Support\CsaSettings;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Shopper\Core\Events\Orders\OrderCancelled;
use Shopper\Core\Events\Orders\OrderCompleted;
use Shopper\Core\Events\Orders\OrderCreated;
use Shopper\Core\Events\Orders\OrderPaid;
use Shopper\ShopperPanel;

/**
 * Self-contained CSA ERP integration module (`app/Integrations/Csa`).
 *
 * Plug-and-play: stays inert until CSA_BASE_URL and CSA_SECRET_KEY are set
 * (and not switched off). Removing this provider from bootstrap/providers.php
 * and deleting app/Integrations/Csa removes the integration completely with
 * zero changes required in generic store code.
 */
final class CsaServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/config/csa.php', 'csa');

        // Memoised per request / job: a long-lived queue or Octane worker
        // must see what staff saved from another process.
        $this->app->scoped(CsaSettings::class);

        $this->registerAddon();
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/config/csa.php' => config_path('csa.php'),
        ], 'csa-config');

        $this->loadMigrationsFrom(__DIR__.'/database/migrations');
        $this->loadViewsFrom(__DIR__.'/resources/views', 'csa');

        $this->registerListeners();

        if ($this->app->runningInConsole()) {
            $this->commands([
                CsaStatusCommand::class,
                CsaSyncPendingCommand::class,
            ]);

            $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
                $schedule->command('csa:sync-pending')
                    ->everyFifteenMinutes()
                    ->withoutOverlapping(30)
                    ->onOneServer()
                    ->when(static fn (): bool => Csa::enabled());
            });
        }
    }

    private function registerAddon(): void
    {
        $this->app->afterResolving('shopper', static function (ShopperPanel $panel): void {
            $addon = new CsaAddon;

            if (! $panel->hasAddon($addon->getId())) {
                $panel->addon($addon);
            }
        });
    }

    private function registerListeners(): void
    {
        Event::listen(OrderCreated::class, QueueCsaSyncOnOrderCreated::class);
        Event::listen(OrderPaid::class, QueueCsaSyncOnOrderPaid::class);
        Event::listen(OrderCompleted::class, QueueCsaSyncOnOrderCompleted::class);
        Event::listen(OrderCancelled::class, QueueCsaCancelOnOrderCancelled::class);
    }
}
