<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { computed } from 'vue';
import OrderStatusBadge from '@/components/account/order-status-badge.vue';
import EmptyState from '@/components/shop/empty-state.vue';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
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

// Laravel's page links carry « and »: the words alone say where they go.
function pageLabel(label: string): string {
    return label.replace(/&laquo;|&raquo;|«|»/g, '').trim();
}
</script>

<template>
    <Head title="Pesanan" />

    <div
        class="flex [scrollbar-width:none] gap-2 overflow-x-auto [&::-webkit-scrollbar]:hidden"
    >
        <button
            v-for="tab in tabs"
            :key="tab.value"
            type="button"
            :aria-pressed="activeTab === tab.value"
            :class="
                cn(
                    'shrink-0 cursor-pointer rounded-full border px-3 py-2 text-xs font-medium transition-colors',
                    activeTab === tab.value
                        ? 'border-primary bg-accent text-primary'
                        : 'border-border bg-background text-muted-foreground hover:text-foreground',
                )
            "
            @click="changeTab(tab.value)"
        >
            {{ tab.label }}
        </button>
    </div>

    <EmptyState
        v-if="!orders.data.length"
        title="Belum ada pesanan"
        description="Pesananmu akan muncul di sini setelah checkout."
        illustration="orders-empty"
        class="mt-8"
    >
        <template #action>
            <Button as-child size="xl">
                <Link :href="shop.index.url()">Belanja sekarang</Link>
            </Button>
        </template>
    </EmptyState>

    <ul v-else class="mt-4 flex flex-col gap-3">
        <li v-for="order in orders.data" :key="order.id">
            <Card class="gap-3">
                <Link
                    :href="ordersShow.url(order.public_id)"
                    class="group flex items-start justify-between gap-3 px-4 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                >
                    <span class="min-w-0">
                        <span
                            class="block text-sm font-medium text-foreground tabular-nums group-hover:underline"
                        >
                            {{ order.number }}
                        </span>
                        <span
                            class="mt-1 block text-xs text-muted-foreground tabular-nums"
                        >
                            {{ formatDate(order.created_at) }} ·
                            {{
                                formatMoney(
                                    order.price_amount,
                                    order.currency_code,
                                )
                            }}
                        </span>
                    </span>
                    <OrderStatusBadge
                        :order="{
                            ...order,
                            is_cod: order.payment_method?.slug === 'cod',
                        }"
                    />
                </Link>

                <ul class="flex flex-col gap-3 px-4">
                    <li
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
                                class="line-clamp-2 text-sm text-foreground hover:underline"
                            >
                                {{ item.name }}
                            </Link>
                            <p
                                v-else
                                class="line-clamp-2 text-sm text-foreground"
                            >
                                {{ item.name }}
                            </p>
                            <p
                                class="mt-1 text-sm text-muted-foreground tabular-nums"
                            >
                                {{ item.quantity }} ×
                                {{
                                    formatMoney(
                                        item.unit_price_amount,
                                        order.currency_code,
                                    )
                                }}
                            </p>
                        </div>
                    </li>
                </ul>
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
                    'inline-flex h-9 min-w-9 items-center justify-center rounded-md px-3 text-sm tabular-nums',
                    link.active
                        ? 'bg-primary text-primary-foreground'
                        : 'text-muted-foreground hover:text-foreground',
                    link.url === null && 'pointer-events-none opacity-40',
                )
            "
        >
            <span v-html="pageLabel(link.label)" />
        </Link>
    </nav>
</template>
