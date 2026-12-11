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

        $menu->group('Integrasi', function (Group $group) use ($canAccess): void {
            $group->weight(20);
            $group->setAuthorized($canAccess);
            $group->collapsible();
            $group->item('Integrasi CSA', function (Item $item) use ($canAccess): void {
                $item->weight(1);
                $item->setAuthorized($canAccess);
                $item->useSpa();
                $item->route('shopper.integrations.csa');
                $item->setIcon('phosphor-plugs-connected');
            });
        });

        return $menu;
    }
}
