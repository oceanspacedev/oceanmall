<script setup lang="ts">
import { computed } from 'vue';
import { useShop } from '@/composables/useShop';
import { formatMoney } from '@/lib/format';
import type { ProductPrice } from '@/types/shop';

type Size = 'sm' | 'md' | 'lg';

const props = withDefaults(
    defineProps<{
        price: ProductPrice | null;
        size?: Size;
    }>(),
    { size: 'sm' },
);

const { currency, taxLabel } = useShop();

const textSize = computed<string>(() => {
    return {
        lg: 'text-2xl',
        md: 'text-base',
        sm: 'text-sm',
    }[props.size];
});

const percentage = computed<number | null>(() => {
    if (
        !props.price ||
        props.price.amount === null ||
        !props.price.compare_amount ||
        props.price.compare_amount <= props.price.amount
    ) {
        return null;
    }

    return Math.round(
        ((props.price.compare_amount - props.price.amount) /
            props.price.compare_amount) *
            100,
    );
});
</script>

<template>
    <div :class="textSize">
        <template v-if="price && price.amount !== null">
            <p class="flex flex-wrap items-baseline gap-x-2">
                <span class="font-semibold text-om-navy tabular-nums">{{
                    formatMoney(price.amount, currency)
                }}</span>
                <span
                    v-if="taxLabel && size !== 'sm'"
                    class="text-xs text-muted-foreground"
                    >{{ taxLabel }}</span
                >
            </p>

            <p
                v-if="percentage"
                class="text-xs text-muted-foreground tabular-nums line-through"
            >
                <span class="sr-only">Harga asli:</span>
                {{ formatMoney(price.compare_amount ?? 0, currency) }}
            </p>
        </template>
        <p v-else class="text-sm font-medium text-muted-foreground">
            Harga belum tersedia
        </p>
    </div>
</template>
