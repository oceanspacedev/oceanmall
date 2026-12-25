<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import PriceDisplay from '@/components/shop/price-display.vue';
import { Badge } from '@/components/ui/badge';
import * as shop from '@/routes/shop';
import type { Product } from '@/types/shop';

const props = defineProps<{ product: Product }>();

const thumbnail = computed<string | null>(
    () => props.product.thumbnail ?? props.product.images?.[0]?.url ?? null,
);

const price = computed(() => {
    const basePrices = props.product.prices ?? [];
    const variantPrices = props.product.variants?.flatMap((v: any) => v.prices ?? []) ?? [];
    
    const allPrices = [...basePrices, ...variantPrices].filter(p => p && p.amount != null);
    
    if (allPrices.length === 0) {
return null;
}
    
    // Sort by cheapest amount first
    allPrices.sort((a, b) => a.amount - b.amount);
    
    return allPrices[0];
});

const percentage = computed<number | null>(() => {
    if (
        price.value?.amount == null ||
        !price.value?.compare_amount ||
        price.value.compare_amount <= price.value.amount
    ) {
        return null;
    }

    return Math.round(
        ((price.value.compare_amount - price.value.amount) /
            price.value.compare_amount) *
            100,
    );
});
</script>

<template>
    <div class="relative">
        <div class="relative aspect-square overflow-hidden rounded-md bg-muted">
            <img
                v-if="thumbnail"
                :src="thumbnail"
                :alt="product.name"
                loading="lazy"
                class="size-full object-cover object-center"
            />
            <Badge
                v-if="percentage"
                variant="sale"
                class="absolute top-1.5 left-1.5 px-1.5 py-0.5 text-[10px] font-bold"
            >
                -{{ percentage }}%
            </Badge>
            <span
                v-if="product.sold_out"
                class="absolute inset-x-0 bottom-0 bg-foreground/70 py-1 text-center text-[11px] font-semibold text-background"
            >
                Habis
            </span>
        </div>

        <h3
            class="mt-2 line-clamp-2 text-[12px] leading-snug font-medium text-foreground"
        >
            <Link :href="shop.product.url({ product: product.slug })">
                <span class="absolute inset-0" />
                {{ product.name }}
            </Link>
        </h3>

        <p
            v-if="product.brand"
            class="mt-0.5 text-[10px] text-muted-foreground"
        >
            {{ product.brand.name }}
        </p>

        <div class="mt-1">
            <PriceDisplay :price="price ?? null" size="sm" />
        </div>
    </div>
</template>
