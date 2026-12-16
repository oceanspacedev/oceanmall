<?php

declare(strict_types=1);

namespace App\Integrations\Csa;

use App\Addons\Store\OrderFromRequest;
use App\Integrations\Csa\Livewire\CsaIntegrationPage;
use App\Integrations\Csa\Livewire\CsaOrderSync;
use App\Integrations\Csa\Models\CsaSyncRecord;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Shopper\Addon\BaseAddon;
use Shopper\Core\Models\Order;
use Shopper\ShopperPanel;
use Shopper\View\OrderRenderHook;

/**
 * CSA ERP admin UI addon: registers the `/cpanel/integrations/csa` configurator
 * & sync monitor page and renders the CSA sync card on Order Detail pages
 * whenever CSA is configured or the order already holds a CSA sync record.
 */
final class CsaAddon extends BaseAddon
{
    public const ID = 'csa';

    public function getId(): string
    {
        return self::ID;
    }

    public function getName(): string
    {
        return 'CSA';
    }

    public function register(ShopperPanel $panel): void
    {
        Livewire::component('csa-order-sync', CsaOrderSync::class);
        Livewire::component('csa-integration-page', CsaIntegrationPage::class);

        $panel->addonSidebar(CsaSidebar::class);

        $panel->addonRoutes(static function (): void {
            Route::get('integrations/csa', CsaIntegrationPage::class)->name('integrations.csa');
        });

        $panel->renderHook(
            OrderRenderHook::DETAIL_MAIN_AFTER,
            static function (): string {
                $order = OrderFromRequest::resolve();

                if (! $order instanceof Order || ! self::rendersCardFor($order)) {
                    return '';
                }

                return view('csa::partials.order-sync-hook', [
                    'order' => $order,
                ])->render();
            },
        );
    }

    public static function rendersCardFor(Order $order): bool
    {
        if (Csa::configured()) {
            return true;
        }

        if (! Schema::hasTable('csa_sync_records')) {
            return false;
        }

        return CsaSyncRecord::query()
            ->where('order_id', $order->id)
            ->exists();
    }
}
