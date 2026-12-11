<?php

declare(strict_types=1);

namespace Tests\Feature\Cpanel;

use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
