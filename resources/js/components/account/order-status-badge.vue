<script setup lang="ts">
import { computed } from 'vue';
import { Badge } from '@/components/ui/badge';
import type { BadgeVariants } from '@/components/ui/badge';

/**
 * One status per order, worded like the app's `orderStage()` (mobile/lib/order-status.ts) and the
 * order tabs: Dibatalkan, Selesai, Tiba di tujuan, Menunggu kurir, Dikirim, Belum bayar, Diproses.
 */
const props = defineProps<{
    order: {
        status: string;
        payment_status: string;
        /** Absent where the page does not carry it (the account overview). */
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
        ['voided', 'refunded'].includes(order.payment_status)
    ) {
        return { label: 'Dibatalkan', variant: 'secondary' };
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

    const paid = PAID.includes(order.payment_status);

    if (!paid && !order.is_cod) {
        return { label: 'Belum bayar', variant: 'warning' };
    }

    // Without the parcels' state a paid order may already be on its way: say only what is known.
    if (paid && order.shipping_status === undefined) {
        return { label: 'Dibayar', variant: 'success' };
    }

    return { label: 'Diproses', variant: 'info' };
});
</script>

<template>
    <Badge :variant="stage.variant">{{ stage.label }}</Badge>
</template>
