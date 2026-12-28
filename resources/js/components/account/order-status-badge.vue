<script setup lang="ts">
import { computed } from 'vue';
import { Badge } from '@/components/ui/badge';
import type { BadgeVariants } from '@/components/ui/badge';

/**
 * One status per order, worded like the app's `orderStage()` (mobile/lib/order-status.ts) and the
 * order tabs: Dibatalkan, Dana dikembalikan, Selesai, Tiba di tujuan, Menunggu kurir, Dikirim,
 * Belum bayar, Diproses.
 */
const props = defineProps<{
    order: {
        status: string;
        /** Kept when staff archive a cancelled order, whose status then no longer says so. */
        cancelled_at?: string | null;
        payment_status: string;
        shipping_status?: string | null;
        /** Every parcel is booked and waits for its courier. */
        awaiting_pickup?: boolean;
        /** Cash on delivery is paid at the door, so it is never "Belum bayar". */
        is_cod?: boolean;
    };
}>();

type Stage = { label: string; variant: BadgeVariants['variant'] };

const PAID = ['paid', 'partially_refunded'];

const stage = computed<Stage>(() => {
    const order = props.order;

    if (
        order.status === 'cancelled' ||
        (order.status === 'archived' && order.cancelled_at) ||
        order.payment_status === 'voided'
    ) {
        return { label: 'Dibatalkan', variant: 'secondary' };
    }

    // Money back without a cancellation, as after a return: the goods were bought and paid.
    if (order.payment_status === 'refunded') {
        return { label: 'Dana dikembalikan', variant: 'secondary' };
    }

    if (order.status === 'completed') {
        return { label: 'Selesai', variant: 'success' };
    }

    if (order.shipping_status === 'returned') {
        return { label: 'Dikembalikan', variant: 'secondary' };
    }

    if (order.shipping_status === 'partially_returned') {
        return { label: 'Dikembalikan sebagian', variant: 'secondary' };
    }

    if (order.shipping_status === 'delivered') {
        return { label: 'Tiba di tujuan', variant: 'info' };
    }

    if (order.shipping_status && order.shipping_status !== 'unfulfilled') {
        return order.awaiting_pickup
            ? { label: 'Menunggu kurir', variant: 'info' }
            : { label: 'Dikirim', variant: 'info' };
    }

    if (!PAID.includes(order.payment_status) && !order.is_cod) {
        return { label: 'Belum bayar', variant: 'warning' };
    }

    return { label: 'Diproses', variant: 'info' };
});
</script>

<template>
    <Badge :variant="stage.variant">{{ stage.label }}</Badge>
</template>
