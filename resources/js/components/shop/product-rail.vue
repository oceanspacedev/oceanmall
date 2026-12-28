<script setup lang="ts">
import ProductCard from '@/components/shop/product-card.vue';
import SectionHeader from '@/components/shop/section-header.vue';
import type { Product } from '@/types/shop';

withDefaults(
    defineProps<{
        title: string;
        href: string;
        products: Product[];
        linkLabel?: string;
    }>(),
    {
        linkLabel: 'Semua',
    },
);
</script>

<template>
    <section v-if="products.length" class="mx-auto max-w-7xl">
        <SectionHeader
            class="mb-3 px-4 sm:px-6"
            :title="title"
            :action-href="href"
            :action-label="linkLabel"
        />

        <!-- The track bleeds to the screen edge while scrolling; the padding and
             the scroll padding keep its first and last card on the page margin. -->
        <div
            class="flex snap-x snap-mandatory scroll-px-4 [scrollbar-width:none] gap-3 overflow-x-auto px-4 sm:scroll-px-6 sm:px-6 [&::-webkit-scrollbar]:hidden"
        >
            <div
                v-for="product in products"
                :key="product.id"
                class="w-38 shrink-0 snap-start sm:w-42"
            >
                <ProductCard :product="product" />
            </div>
        </div>
    </section>
</template>
