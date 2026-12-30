<?php

declare(strict_types=1);

namespace App\Addons\Store;

use App\Livewire\Shopper\Account\Profile;
use App\Livewire\Shopper\Account\TwoFactor;
use App\Livewire\Shopper\Customers\Orders as CustomerOrders;
use App\Livewire\Shopper\Dashboard\OperationalAlerts;
use App\Livewire\Shopper\Dashboard\RecentOrders;
use App\Livewire\Shopper\Dashboard\RevenueChart;
use App\Livewire\Shopper\Dashboard\StatCards;
use App\Livewire\Shopper\Dashboard\TopSellingProducts;
use App\Livewire\Shopper\InitializationWizard;
use App\Livewire\Shopper\InventoryForm;
use App\Livewire\Shopper\OrderAllocationOverride;
use App\Livewire\Shopper\OrderCustomer;
use App\Livewire\Shopper\OrderFinanceOpsPanel;
use App\Livewire\Shopper\OrderFulfillment;
use App\Livewire\Shopper\OrderItems;
use App\Livewire\Shopper\OrderNotes;
use App\Livewire\Shopper\OrderPaymentTransactions;
use App\Livewire\Shopper\OrderSummary;
use App\Livewire\Shopper\Pages\AllocationOverrideLogs;
use App\Livewire\Shopper\Pages\BundleIndex;
use App\Livewire\Shopper\Pages\FinanceReports;
use App\Livewire\Shopper\Pages\ManualPaymentProofs;
use App\Livewire\Shopper\Pages\OrderReturns;
use App\Livewire\Shopper\Pages\PaymentDisputes;
use App\Livewire\Shopper\Products;
use App\Livewire\Shopper\Settings\TeamPermissions;
use App\Livewire\Shopper\Settings\UsersRole;
use App\Livewire\Shopper\SlideOvers\AddProduct;
use App\Livewire\Shopper\SlideOvers\AddVariant;
use App\Livewire\Shopper\SlideOvers\AttributeValues;
use App\Livewire\Shopper\SlideOvers\CategoryForm;
use App\Livewire\Shopper\SlideOvers\CollectionRules;
use App\Livewire\Shopper\SlideOvers\CreateShippingLabel;
use App\Livewire\Shopper\SlideOvers\CreateTeamMember;
use App\Livewire\Shopper\SlideOvers\DiscountForm;
use App\Livewire\Shopper\SlideOvers\GenerateVariants;
use App\Livewire\Shopper\SlideOvers\ManagePricing;
use App\Livewire\Shopper\SlideOvers\ReviewDetail;
use App\Livewire\Shopper\SlideOvers\ShipmentAddEvent;
use App\Livewire\Shopper\SlideOvers\ShipmentDetail;
use App\Livewire\Shopper\SlideOvers\UpdateVariant;
use App\Livewire\Shopper\SlideOvers\ZoneForm;
use App\Models\User;
use App\Support\StaffTwoFactor;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Field;
use Filament\Schemas\Schema;
use Filament\Support\Colors\Color;
use Filament\Support\Facades\FilamentColor;
use Filament\Tables\Columns\Column;
use Filament\Tables\Filters\BaseFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Shopper\Addon\BaseAddon;
use Shopper\Core\Models\Order;
use Shopper\ShopperPanel;
use Shopper\View\LayoutRenderHook;
use Shopper\View\OrderRenderHook;

/**
 * Always-on OceanMall store customisations of the Shopper admin. Nothing here
 * names a provider: each override decides per order from the order's own
 * payment / shipping drivers (App\Payment\PaymentActions,
 * App\Shipping\ShippingCapabilities) and falls back to Shopper's stock
 * behaviour for manual methods and carriers.
 *
 * - order summary (multi-shipment shipping cost, tax inclusivity),
 * - order customer (keeps Shopper's address unless a provider panel shows it),
 * - fulfillment card / create-label / add-event slide-overs (provider AWB for
 *   provider-fulfilled orders, Shopper's own flow otherwise),
 * - location form (coordinates + origin IDs for configured providers),
 * - multi-warehouse allocation override card.
 *
 * Provider UI lives in that provider's own addon (e.g. 'komerce').
 */
final class OceanMallStoreAddon extends BaseAddon
{
    public const ID = 'oceanmall-store';

    public function getId(): string
    {
        return self::ID;
    }

    public function getName(): string
    {
        return 'OceanMall Store';
    }

    public function register(ShopperPanel $panel): void
    {
        $panel->addonLivewireComponents([
            'initialize-wizard' => InitializationWizard::class,
            'settings.locations.form' => InventoryForm::class,
            'slide-overs.create-team-member' => CreateTeamMember::class,
            'settings.team.permissions' => TeamPermissions::class,
            'settings.team.users' => UsersRole::class,
            'account.profile' => Profile::class,
            'account.two-factor' => TwoFactor::class,
            'products.form.inventory' => Products\Inventory::class,
            'products.variant-stock' => Products\VariantStock::class,
            'products.form.shipping' => Products\Shipping::class,
            'customers.orders' => CustomerOrders::class,
            'order-summary' => OrderSummary::class,
            'order-items' => OrderItems::class,
            'order-customer' => OrderCustomer::class,
            'order-fulfillment' => OrderFulfillment::class,
            'slide-overs.create-shipping-label' => CreateShippingLabel::class,
            'slide-overs.review-detail' => ReviewDetail::class,
            'slide-overs.discount-form' => DiscountForm::class,
            'slide-overs.collection-rules' => CollectionRules::class,
            'slide-overs.add-product' => AddProduct::class,
            'slide-overs.manage-pricing' => ManagePricing::class,
            'slide-overs.add-variant' => AddVariant::class,
            'slide-overs.generate-variants' => GenerateVariants::class,
            'slide-overs.update-variant' => UpdateVariant::class,
            'slide-overs.shipment-add-event' => ShipmentAddEvent::class,
            'slide-overs.shipment-detail' => ShipmentDetail::class,
            'slide-overs.zone-form' => ZoneForm::class,
            'slide-overs.category-form' => CategoryForm::class,
            'slide-overs.attribute-values' => AttributeValues::class,
        ]);

        Livewire::component('order-allocation-override', OrderAllocationOverride::class);
        Livewire::component('order-payment-transactions', OrderPaymentTransactions::class);
        Livewire::component('order-notes', OrderNotes::class);
        Livewire::component('order-finance-ops-panel', OrderFinanceOpsPanel::class);
        Livewire::component('oceanmall-dashboard.operational-alerts', OperationalAlerts::class);
        Livewire::component('oceanmall-dashboard.stat-cards', StatCards::class);
        Livewire::component('oceanmall-dashboard.revenue-chart', RevenueChart::class);
        Livewire::component('oceanmall-dashboard.top-selling-products', TopSellingProducts::class);
        Livewire::component('oceanmall-dashboard.recent-orders', RecentOrders::class);

        $panel->addonSidebar(OceanMallStoreSidebar::class);
        // Built here (resources/css/cpanel.css): Shopper's own file lacks the styles of the Filament installed.
        $panel->registerViteTheme('resources/css/cpanel.css');
        // Shopper gives "partially refunded" and "partially returned" this colour and never registers it: a black badge.
        FilamentColor::register(['orange' => Color::Orange]);
        $this->writeDatesInIndonesianOrder();
        $this->translateUnlabelledNames();
        // Versioned: browsers keep an unversioned stylesheet across releases.
        $panel->addonStyles(['css/cpanel-addon.css?v='.hash_file('xxh32', public_path('css/cpanel-addon.css'))]);

        $panel->addonRoutes(static function (): void {
            Route::get('orders/payment-proofs', ManualPaymentProofs::class)->name('orders.payment-proofs');
            Route::get('orders/returns', OrderReturns::class)->name('orders.returns');
            Route::get('orders/disputes', PaymentDisputes::class)->name('orders.disputes');
            Route::get('orders/allocation-logs', AllocationOverrideLogs::class)->name('orders.allocation-logs');
            Route::get('reports/finance', FinanceReports::class)->name('reports.finance');
            Route::get('products/bundles', BundleIndex::class)->name('products.bundles');
        });

        // Without it, staff who must set up a second factor see every menu
        // item lead back to the profile page and no reason why.
        $panel->renderHook(
            LayoutRenderHook::ACCOUNT_START,
            static function (): string {
                $user = Auth::user();

                return $user instanceof User && config('shopper.auth.require_two_factor')
                    ? view('shopper.partials.two-factor-required', ['open' => StaffTwoFactor::mustEnrol($user)])->render()
                    : '';
            },
        );

        $panel->renderHook(
            OrderRenderHook::DETAIL_MAIN_AFTER,
            static function (): string {
                $order = OrderFromRequest::resolve();

                if (! $order instanceof Order) {
                    return '';
                }

                return view('shopper.partials.order-main-after-hook', [
                    'order' => $order,
                ])->render();
            },
        );

        $panel->renderHook(
            OrderRenderHook::DETAIL_SIDEBAR_AFTER,
            static function (): string {
                $order = OrderFromRequest::resolve();

                if (! $order instanceof Order) {
                    return '';
                }

                return view('shopper.partials.order-sidebar-after-hook', [
                    'order' => $order,
                ])->render();
            },
        );
    }

    /**
     * Where Shopper names no label Filament makes one of the field's name ("Is enabled", "Image"):
     * that text is looked up in lang/id.json. A label already in Indonesian stays as it is.
     */
    private function translateUnlabelledNames(): void
    {
        Column::configureUsing(static fn (Column $column): Column => $column->translateLabel());
        BaseFilter::configureUsing(static fn (BaseFilter $filter): BaseFilter => $filter->translateLabel());
        Field::configureUsing(static fn (Field $field): Field => $field->translateLabel());
    }

    /** Filament writes "Des 17, 2026" wherever a column or a picker names no format of its own. */
    private function writeDatesInIndonesianOrder(): void
    {
        Table::configureUsing(static fn (Table $table): Table => $table
            ->defaultDateDisplayFormat('j M Y')
            ->defaultDateTimeDisplayFormat('j M Y H:i'));
        Schema::configureUsing(static fn (Schema $schema): Schema => $schema
            ->defaultDateDisplayFormat('j M Y')
            ->defaultDateTimeDisplayFormat('j M Y H:i'));
        DateTimePicker::configureUsing(static fn (DateTimePicker $picker): DateTimePicker => $picker
            ->defaultDateDisplayFormat('j M Y')
            ->defaultDateTimeDisplayFormat('j M Y H:i')
            ->defaultDateTimeWithSecondsDisplayFormat('j M Y H:i'));
    }
}
