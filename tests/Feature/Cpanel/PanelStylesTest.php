<?php

declare(strict_types=1);

namespace Tests\Feature\Cpanel;

use Filament\Support\Facades\FilamentColor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Vite;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Core\Enum\FulfillmentStatus;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Enum\ShipmentStatus;
use Shopper\Core\Enum\ShippingStatus;
use Tests\TestCase;

/**
 * Shopper's own stylesheet is built against an older Filament than the one
 * installed: buttons kept room for a hidden spinner, chosen currencies fell out
 * of their field. The panel is styled by our build (resources/css/cpanel.css).
 */
final class PanelStylesTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_panel_loads_the_stylesheet_built_here(): void
    {
        $this->configureShopperCpanel();

        $this->get(route('shopper.login'))
            ->assertOk()
            ->assertSee(Vite::asset('resources/css/cpanel.css'))
            ->assertDontSee('assets/shopper.css');
    }

    /** Filament components the panel uses, and utility classes only our own views use. */
    public function test_the_stylesheet_covers_the_installed_filament_and_our_own_views(): void
    {
        $css = file_get_contents(public_path('build/'.str(Vite::asset('resources/css/cpanel.css'))->after('/build/')));

        foreach (['.fi-loading-indicator-default', '.fi-select-input-ctn-multiple', '.fi-fo-date-time-picker-calendar-week', '.fi-in-text-item'] as $selector) {
            $this->assertStringContainsString($selector, $css);
        }
    }

    /** @return iterable<string, array{class-string}> */
    public static function statuses(): iterable
    {
        foreach ([OrderStatus::class, PaymentStatus::class, ShippingStatus::class, ShipmentStatus::class, FulfillmentStatus::class] as $status) {
            yield class_basename($status) => [$status];
        }
    }

    /** A colour nobody registered is a black badge ("partially refunded" was one). */
    #[DataProvider('statuses')]
    public function test_every_status_has_a_colour_the_panel_knows(string $status): void
    {
        foreach ($status::cases() as $case) {
            $this->assertArrayHasKey($case->getColor(), FilamentColor::getColors(), $case->name);
        }
    }
}
