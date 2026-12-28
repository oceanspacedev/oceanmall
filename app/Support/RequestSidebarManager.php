<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Container\Container;
use Shopper\Sidebar\Infrastructure\SidebarResolver;
use Shopper\Sidebar\SidebarManager;

/**
 * Builds the /cpanel menu for one request, in that request's own container.
 *
 * Shopper's manager writes the built menu to the container it was created with.
 * Under Octane that is the application every request is copied from: the first
 * page of a worker had no menu (its copy was made before the menu was written),
 * and each later page added its badges to the menu of the page before.
 */
final class RequestSidebarManager extends SidebarManager
{
    public function resolve(): void
    {
        $app = Container::getInstance();

        foreach ($this->sidebars as $name) {
            // Forgets a menu built earlier in this container.
            $app->bind($name);
            $app->instance($name, $app->make(SidebarResolver::class)->resolve($name));
        }
    }
}
