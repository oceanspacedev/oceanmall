<?php

declare(strict_types=1);

namespace Tests\Feature\Cpanel;

use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Octane\CurrentApplication;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Models\Order;
use Shopper\Sidebar\AdminSidebar;
use Shopper\Sidebar\SidebarManager;
use Tests\TestCase;

final class SidebarIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_sidebar_is_rebuilt_for_each_staff_request(): void
    {
        $this->configureShopperCpanel();
        $admin = User::factory()->create()->assignRole(config('shopper.admin.roles.admin'));
        $staff = User::factory()->create()->givePermissionTo(['access_dashboard', 'browse_orders']);

        $firstAdmin = $this->sidebarLinks($admin);
        $this->assertGreaterThan(0, $firstAdmin['orders']);
        $this->assertGreaterThan(0, $firstAdmin['finance']);

        $staffLinks = $this->sidebarLinks($staff);
        $this->assertSame($firstAdmin['orders'], $staffLinks['orders']);
        $this->assertSame(0, $staffLinks['finance']);
        $this->assertSame($firstAdmin, $this->sidebarLinks($admin));
    }

    public function test_a_page_shows_its_own_badges_only(): void
    {
        $this->configureShopperCpanel();
        $admin = User::factory()->create()->assignRole(config('shopper.admin.roles.admin'));
        Order::factory()->create(['customer_id' => $admin->id, 'status' => OrderStatus::New]);

        $badges = fn (): int => substr_count(
            (string) $this->actingAs($admin)->get(route('shopper.dashboard'))->assertOk()->getContent(),
            'sh-sidebar-item-badge-warning',
        );

        $first = $badges();
        $this->assertGreaterThan(0, $first);
        $this->assertSame($first, $badges());
        $this->assertSame($first, $badges());
    }

    /**
     * Octane answers each request with a copy of one application, and the
     * manager is made in that application, before any copy.
     */
    public function test_an_octane_request_builds_the_menu_in_its_own_copy(): void
    {
        $this->configureShopperCpanel();
        $this->actingAs(User::factory()->create()->assignRole(config('shopper.admin.roles.admin')));
        $manager = $this->app->make(SidebarManager::class);

        try {
            foreach ([1, 2] as $request) {
                $copy = clone $this->app;
                CurrentApplication::set($copy);
                $manager->resolve();

                $this->assertNotEmpty($copy->make(AdminSidebar::class)->getMenu()->getGroups(), "Request {$request} has no menu.");
                $this->assertFalse($this->app->bound(AdminSidebar::class), "Request {$request} left its menu for the next one.");
            }
        } finally {
            CurrentApplication::set($this->app);
        }
    }

    private function sidebarLinks(User $user): array
    {
        $response = $this->actingAs($user)->get(route('shopper.dashboard'))->assertOk();

        $document = new DOMDocument;
        $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        $orders = route('shopper.orders.index');
        $finance = route('shopper.reports.finance');

        return [
            'orders' => (int) $xpath->evaluate("count(//a[@href='$orders'])"),
            'finance' => (int) $xpath->evaluate("count(//a[@href='$finance'])"),
        ];
    }
}
