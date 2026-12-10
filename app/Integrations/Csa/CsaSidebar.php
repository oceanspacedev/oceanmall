<?php

declare(strict_types=1);

namespace App\Integrations\Csa;

use Illuminate\Support\Facades\Gate;
use Shopper\Sidebar\AbstractAdminSidebar;
use Shopper\Sidebar\Contracts\Builder\Group;
use Shopper\Sidebar\Contracts\Builder\Item;
use Shopper\Sidebar\Contracts\Builder\Menu;

final class CsaSidebar extends AbstractAdminSidebar
{
    public function extendWith(Menu $menu): Menu
    {
        $canAccess = (bool) ($this->user !== null && (
            $this->user->isAdmin()
            || Gate::forUser($this->user)->allows('finance-dashboard')
            || $this->user->can('browse_orders')
        ));

        $menu->group('Laporan', function (Group $group) use ($canAccess): void {
            $group->weight(15);
            $group->setAuthorized($canAccess);
            $group->item('Integrasi CSA', function (Item $item) use ($canAccess): void {
                $item->weight(2);
                $item->setAuthorized($canAccess);
                $item->useSpa();
                $item->route('shopper.integrations.csa');
            });
        });

        return $menu;
    }
}
