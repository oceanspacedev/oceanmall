<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { Bell, ChevronRight } from 'lucide-vue-next';
import OrderStatusBadge from '@/components/account/order-status-badge.vue';
import EmptyState from '@/components/shop/empty-state.vue';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { formatMoney } from '@/lib/format';
import {
    addresses as accountAddresses,
    notifications as accountNotifications,
    orders as accountOrders,
} from '@/routes/account';
import { show as accountOrderShow } from '@/routes/account/orders';
import * as profile from '@/routes/profile';
import * as shop from '@/routes/shop';

type RecentOrder = {
    id: number;
    /** The code of the order's links. */
    public_id: string;
    number: string;
    price_amount: number;
    currency_code: string;
    status: string;
    payment_status: string;
    shipping_status: string;
    /** Every parcel is booked and waits for its courier. */
    awaiting_pickup: boolean;
    is_cod: boolean;
    cancelled_at: string | null;
    created_at: string | null;
};

defineProps<{
    recentOrders: RecentOrder[];
    unreadNotifications: number;
}>();

const shortcuts = [
    { href: accountOrders.url(), label: 'Pesanan' },
    { href: accountAddresses.url(), label: 'Alamat' },
    { href: profile.edit.url(), label: 'Profil' },
] as const;

function formatDate(value: string | null): string {
    if (!value) {
        return '';
    }

    return new Date(value).toLocaleDateString('id-ID', {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
    });
}
</script>

<template>
    <Head title="Akun" />

    <div class="flex flex-col gap-6 lg:gap-8">
        <Button
            v-if="unreadNotifications > 0"
            as-child
            variant="outline"
            class="w-fit"
        >
            <Link :href="accountNotifications.url()">
                <Bell aria-hidden="true" />
                <span class="tabular-nums">
                    {{ unreadNotifications }} notifikasi belum dibaca
                </span>
            </Link>
        </Button>

        <Card class="gap-0 overflow-hidden py-0">
            <div
                class="flex items-center justify-between gap-3 border-b border-border px-4 py-3"
            >
                <h2 class="text-base font-medium text-foreground">
                    Pesanan terbaru
                </h2>
                <Link
                    :href="accountOrders.url()"
                    class="om-action-primary hover:underline"
                >
                    Lihat semua
                </Link>
            </div>
            <template v-if="recentOrders.length">
                <Link
                    v-for="order in recentOrders"
                    :key="order.id"
                    :href="accountOrderShow.url(order.public_id)"
                    class="flex items-center gap-3 border-b border-border px-4 py-3 transition-colors last:border-b-0 hover:bg-muted"
                >
                    <span class="min-w-0 flex-1">
                        <span
                            class="block text-sm font-medium text-foreground tabular-nums"
                        >
                            {{ order.number }}
                        </span>
                        <span
                            class="mt-1 block text-xs text-muted-foreground tabular-nums"
                        >
                            {{ formatDate(order.created_at) }}
                            ·
                            {{
                                formatMoney(
                                    order.price_amount,
                                    order.currency_code || 'IDR',
                                )
                            }}
                        </span>
                    </span>
                    <OrderStatusBadge :order="order" />
                    <ChevronRight
                        class="size-4 shrink-0 text-muted-foreground"
                        aria-hidden="true"
                    />
                </Link>
            </template>
            <EmptyState
                v-else
                illustration="orders-empty"
                compact
                title="Belum ada pesanan"
                description="Pesananmu akan muncul di sini setelah checkout."
                class="py-8"
            >
                <template #action>
                    <Button as-child>
                        <Link :href="shop.index.url()">Belanja sekarang</Link>
                    </Button>
                </template>
            </EmptyState>
        </Card>

        <Card class="gap-0 overflow-hidden py-0">
            <nav aria-label="Akun">
                <Link
                    v-for="item in shortcuts"
                    :key="item.href"
                    :href="item.href"
                    class="flex items-center justify-between gap-3 border-b border-border px-4 py-3 text-sm font-medium text-foreground transition-colors last:border-b-0 hover:bg-muted"
                >
                    {{ item.label }}
                    <ChevronRight
                        class="size-4 shrink-0 text-muted-foreground"
                        aria-hidden="true"
                    />
                </Link>
            </nav>
        </Card>
    </div>
</template>
