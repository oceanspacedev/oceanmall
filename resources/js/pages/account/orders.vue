<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { computed } from 'vue';
import OrderStatusBadge from '@/components/account/order-status-badge.vue';
import EmptyState from '@/components/shop/empty-state.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { formatMoney } from '@/lib/format';
import { cn } from '@/lib/utils';
import { orders as accountOrders } from '@/routes/account';
import { show as ordersShow } from '@/routes/account/orders';
import * as shop from '@/routes/shop';

type OrderItem = {
    id: number;
    name: string;
    sku: string | null;
    quantity: number;
    unit_price_amount: number;
    thumbnail_url?: string | null;
    product_slug?: string | null;
    product?: {
        slug?: string;
        thumbnail?: string | null;
        images?: Array<{ url: string }>;
        product?: {
            slug?: string;
            thumbnail?: string | null;
            images?: Array<{ url: string }>;
        } | null;
    } | null;
};

type Address = {
    street_address?: string | null;
    street_address_plus?: string | null;
    city?: string | null;
    postal_code?: string | null;
    country_name?: string | null;
};

type Order = {
    id: number;
    /** The code of the order's links. */
    public_id: string;
    number: string;
    created_at: string;
    updated_at: string;
    price_amount: number;
    currency_code: string;
    status: string;
    payment_status: string;
    shipping_status: string;
    /** Every parcel is booked and waits for its courier. */
    awaiting_pickup?: boolean;
    payment_method?: { id: number; slug: string } | null;
    shipping_address: Address | null;
    items: OrderItem[];
};

type Paginated<T> = {
    data: T[];
    total: number;
    current_page: number;
    last_page: number;
    links: Array<{ url: string | null; label: string; active: boolean }>;
};

const props = defineProps<{
    orders: Paginated<Order>;
    filters: { tab: string };
}>();

const tabs = [
    { value: 'all', label: 'Semua' },
    { value: 'unpaid', label: 'Belum bayar' },
    { value: 'processing', label: 'Diproses' },
    { value: 'shipped', label: 'Dikirim' },
    { value: 'completed', label: 'Selesai' },
    { value: 'cancelled', label: 'Dibatalkan' },
];

const activeTab = computed<string>(() => props.filters.tab || 'all');

function changeTab(value: string): void {
    router.get(
        accountOrders.url(),
        { tab: value },
        { preserveScroll: true, preserveState: true, replace: true },
    );
}

function formatDate(value: string): string {
    return new Date(value).toLocaleDateString('id-ID', {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
    });
}

function itemThumbnail(item: OrderItem): string | null {
    return (
        item.thumbnail_url ??
        item.product?.thumbnail ??
        item.product?.images?.[0]?.url ??
        item.product?.product?.thumbnail ??
        item.product?.product?.images?.[0]?.url ??
        null
    );
}

function itemProductSlug(item: OrderItem): string | null {
    return (
        item.product_slug ??
        item.product?.slug ??
        item.product?.product?.slug ??
        null
    );
}

function shippingLabel(order: Order): string {
    if (order.shipping_status === 'delivered') {
        return order.status === 'completed' ? 'Selesai' : 'Terkirim';
    }

    if (
        order.shipping_status === 'shipped' ||
        order.shipping_status === 'partially_shipped'
    ) {
        return order.awaiting_pickup ? 'Dikemas' : 'Dalam pengiriman';
    }

    if (order.shipping_status === 'returned') {
        return 'Dikembalikan';
    }

    if (order.shipping_status === 'partially_returned') {
        return 'Dikembalikan sebagian';
    }

    if (order.status === 'completed') {
        return 'Selesai';
    }

    if (
        (order.payment_status === 'pending' ||
            order.payment_status === 'authorized') &&
        order.shipping_status === 'unfulfilled' &&
        order.payment_method?.slug !== 'cod'
    ) {
        return 'Menunggu pembayaran';
    }

    return 'Diproses';
}
</script>

<template>
    <Head title="Pesanan" />

    <div
        class="flex [scrollbar-width:none] gap-1 overflow-x-auto [&::-webkit-scrollbar]:hidden"
    >
        <Badge
            v-for="tab in tabs"
            :key="tab.value"
            as="button"
            type="button"
            :variant="activeTab === tab.value ? 'default' : 'secondary'"
            :class="
                cn(
                    'shrink-0 cursor-pointer px-3 py-1.5 text-[12px] font-semibold',
                    activeTab !== tab.value &&
                        'bg-muted text-muted-foreground hover:bg-muted/80',
                )
            "
            @click="changeTab(tab.value)"
        >
            {{ tab.label }}
        </Badge>
    </div>

    <EmptyState
        v-if="!orders.data.length"
        title="Belum ada pesanan"
        description="Pesananmu akan muncul di sini setelah checkout."
        illustration="orders-empty"
        class="mt-10"
    >
        <template #action>
            <Button as-child size="xl">
                <Link :href="shop.index.url()"> Belanja sekarang </Link>
            </Button>
        </template>
    </EmptyState>

    <ul v-else class="mt-4 flex flex-col gap-3">
        <li v-for="order in orders.data" :key="order.id">
            <Card class="gap-0 overflow-hidden py-0 shadow-none">
                <div
                    class="flex items-center justify-between gap-3 border-b border-border bg-muted/50 px-3.5 py-2.5"
                >
                    <div class="min-w-0">
                        <p class="text-[13px] font-semibold text-foreground">
                            #{{ order.number }}
                        </p>
                        <p class="mt-0.5 text-xs text-muted-foreground">
                            {{ formatDate(order.created_at) }} ·
                            {{
                                formatMoney(
                                    order.price_amount,
                                    order.currency_code,
                                )
                            }}
                        </p>
                    </div>
                    <Link
                        :href="ordersShow.url(order.public_id)"
                        class="om-action-primary shrink-0"
                    >
                        Detail
                    </Link>
                </div>

                <CardContent class="px-3.5 py-3">
                    <div class="flex flex-wrap items-center gap-2">
                        <template v-if="order.status === 'cancelled'">
                            <OrderStatusBadge
                                :status="order.status"
                                type="order"
                            />
                        </template>
                        <template v-else>
                            <p
                                class="text-[13px] font-semibold text-foreground"
                            >
                                {{ shippingLabel(order) }}
                            </p>
                            <OrderStatusBadge
                                :status="order.payment_status"
                                type="payment"
                            />
                            <OrderStatusBadge
                                :status="order.shipping_status"
                                :awaiting-pickup="order.awaiting_pickup"
                                type="shipping"
                            />
                        </template>
                    </div>

                    <div class="mt-3 flex flex-col gap-2.5">
                        <div
                            v-for="item in order.items"
                            :key="item.id"
                            class="flex gap-3"
                        >
                            <div
                                class="size-14 shrink-0 overflow-hidden rounded-md bg-muted"
                            >
                                <img
                                    v-if="itemThumbnail(item)"
                                    :src="itemThumbnail(item)!"
                                    :alt="item.name"
                                    loading="lazy"
                                    class="size-full object-cover object-center"
                                />
                            </div>
                            <div class="min-w-0 flex-1">
                                <Link
                                    v-if="itemProductSlug(item)"
                                    :href="
                                        shop.product.url({
                                            product: itemProductSlug(item)!,
                                        })
                                    "
                                    class="line-clamp-2 text-[13px] font-medium text-foreground"
                                >
                                    {{ item.name }}
                                </Link>
                                <p
                                    v-else
                                    class="line-clamp-2 text-[13px] font-medium text-foreground"
                                >
                                    {{ item.name }}
                                </p>
                                <p class="mt-0.5 text-sm text-muted-foreground">
                                    {{ item.quantity }}×
                                    {{
                                        formatMoney(
                                            item.unit_price_amount,
                                            order.currency_code,
                                        )
                                    }}
                                </p>
                            </div>
                        </div>
                    </div>
                </CardContent>
            </Card>
        </li>
    </ul>

    <nav
        v-if="orders.last_page > 1"
        class="mt-6 flex justify-center gap-1"
        aria-label="Pagination"
    >
        <Link
            v-for="link in orders.links"
            :key="link.label"
            :href="link.url ?? '#'"
            :class="
                cn(
                    'inline-flex h-9 min-w-9 items-center justify-center rounded-md px-2.5 text-[13px]',
                    link.active
                        ? 'bg-primary text-primary-foreground'
                        : 'text-muted-foreground',
                    link.url === null && 'pointer-events-none opacity-40',
                )
            "
        >
            <span v-html="link.label" />
        </Link>
    </nav>
</template>
