import './generated.d.ts';

import type {
    Address,
    Brand as BaseBrand,
    Cart as BaseCart,
    CartLine as BaseCartLine,
    Category as BaseCategory,
    Channel,
    Collection as BaseCollection,
    Media,
    Order as BaseOrder,
    OrderItem as BaseOrderItem,
    Price,
    Product as BaseProduct,
    ProductVariant as BaseProductVariant,
} from '@shopperlabs/shopper-types';

export { isNoDivisionCurrency } from '@/lib/format';
export { AddressType } from '@shopperlabs/shopper-types';

export type {
    Address,
    Channel,
    Country,
    Media,
    OrderStatus,
    PaymentStatus,
    Price,
    ShippingStatus,
} from '@shopperlabs/shopper-types';

type AddressData = App.DTO.AddressData;
type CountryByZoneData = App.DTO.CountryByZoneData;

type WithStorefrontMedia = {
    thumbnail?: string | null;
    images?: Media[];
};

export type Brand = BaseBrand &
    WithStorefrontMedia & {
        products_count?: number;
    };

export type Category = BaseCategory &
    WithStorefrontMedia & {
        products_count?: number;
    };

export type NavCategory = Pick<BaseCategory, 'id' | 'name' | 'slug'>;

export type Collection = BaseCollection &
    WithStorefrontMedia & {
        products_count?: number;
    };

/** One SKU inside a bundle: its name and the units of it in one bundle. */
export type BundleItem = {
    name: string;
    quantity: number;
};

/** Null when the SKU is no bundle. */
type WithBundleItems = {
    bundle_items?: BundleItem[] | null;
};

export type ProductVariant = Omit<BaseProductVariant, 'thumbnail' | 'images'> &
    WithStorefrontMedia &
    WithBundleItems;

export type Product = Omit<
    BaseProduct,
    'variants' | 'related_products' | 'thumbnail' | 'images'
> &
    WithStorefrontMedia &
    WithBundleItems & {
        variants?: ProductVariant[];
        related_products?: Product[];
        /** On a catalogue card: nothing of it can be ordered now. */
        sold_out?: boolean;
    };

export type CollectionRail = Collection & {
    products: Product[];
};

export type ProductPrice = Price;

export type VariantOptions = {
    productOptions: Array<{
        id: number;
        name: string;
        slug: string;
        type: string;
        values: Array<{ id: number; value: string; key?: string | null }>;
    }>;
    variantIndex: Record<string, number>;
    variantMap: Record<
        number,
        {
            id: number;
            values: number[];
            stock: number;
            allow_backorder: boolean;
        }
    >;
    availabilityMatrix: Record<number, Record<number, boolean>>;
    hasStructuredAttributes: boolean;
};

export type CartLine = BaseCartLine & {
    purchasable: Product | ProductVariant;
};

export type CartContext = {
    subtotal: number;
    discountTotal: number;
    taxTotal: number;
    total: number;
    taxInclusive: boolean;
    lineSubtotals: Record<number, number>;
};

export type Cart = BaseCart & {
    lines: CartLine[];
};

export type OrderItem = BaseOrderItem &
    WithBundleItems & {
        product: Product | ProductVariant | null;
    };

export type Order = Omit<
    BaseOrder,
    'shippingAddress' | 'billingAddress' | 'items'
> & {
    items: OrderItem[];
    shipping_address: Address | null;
    billing_address: Address | null;
};

export type DeliveryOption = {
    service_code: string | number;
    service_name: string;
    carrier_code: string;
    carrier_name: string | null;
    carrier_logo: string | null;
    description: string | null;
    currency: string;
    amount: number;
    estimated_days: number | null;
    /** Shopper shipping driver that quoted the rate ('manual' for zone options). */
    driver?: string | null;
    is_cod?: boolean | null;
    kiriminaja_cod?: boolean | null;
    available_for_cash_on_delivery?: boolean | null;
};

/** What the configured shipping drivers need from the address form. */
export type ShippingCapabilities = {
    destinationSearch: boolean;
    requiresDestination: boolean;
    requiresCoordinates: boolean;
};

/**
 * What the customer does to pay an order, as returned by the order's payment
 * driver (App\Payment\PaymentActions). `data` depends on `kind`:
 * instructions / qr: VA or QR payload; redirect: { url }; client_secret:
 * { client_secret }; none: { title, description, instructions } of the method.
 */
export type PaymentAction = {
    driver: string;
    kind: 'instructions' | 'redirect' | 'client_secret' | 'qr' | 'none';
    data: Record<string, unknown>;
};

/** Provider-neutral destination fields on an address. */
export type AddressDestinationFields = {
    destination_id?: string | null;
    destination_label?: string | null;
    destination_driver?: string | null;
    pin_point?: string | null;
};

export type ZoneSession = {
    country_code: string;
    country_name: string;
    currency_code: string;
    zone_id: number;
};

export type FooterPaymentMethod = {
    key: string;
    title: string;
    logo: string | null;
    driver: string;
};

export type FooterShippingCourier = {
    code: string;
    label: string;
    logo: string | null;
};

export type ShopSharedProps = {
    cart_count: number;
    /** The cart this page shows (null when none): the country switch sends it back. */
    cart_id: number | null;
    zone: ZoneSession | null;
    currency: string;
    channels: Channel[];
    available_zones: CountryByZoneData[];
    tax_label: string;
    nav_categories: NavCategory[];
    footer_categories: NavCategory[];
    payment_methods: FooterPaymentMethod[];
    shipping_couriers: FooterShippingCourier[];
    // Null while the legal pages are not published.
    legal: LegalLinks | null;
    seller: StoreIdentity;
    mobile_apps?: MobileAppLinks;
};

export type MobileAppLinks = {
    play_store: string | null;
    app_store: string | null;
};

export type LegalLinks = {
    terms: string;
    privacy: string;
    returns: string;
    support: string;
};

export type StoreIdentity = {
    name: string;
    legal_name: string | null;
    address: string | null;
    email: string | null;
    phone: string | null;
};

export type StripePayment = {
    client_secret: string;
    publishable_key: string;
};

export type { AddressData, CountryByZoneData };
