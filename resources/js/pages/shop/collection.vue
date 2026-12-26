<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import AppPageHeader from '@/components/shop/app-page-header.vue';
import Container from '@/components/shop/container.vue';
import EmptyState from '@/components/shop/empty-state.vue';
import FilterSelect from '@/components/shop/filter-select.vue';
import PagePagination from '@/components/shop/page-pagination.vue';
import ProductCard from '@/components/shop/product-card.vue';
import { stripHtml } from '@/lib/format';
import { home } from '@/routes';
import * as shop from '@/routes/shop';
import type { Collection, Product } from '@/types/shop';

type Paginated<T> = {
    data: T[];
    total: number;
    current_page: number;
    last_page: number;
    links: Array<{ url: string | null; label: string; active: boolean }>;
};

const props = defineProps<{
    collection: Collection;
    products: Paginated<Product>;
    filters: { sort: string };
}>();

const sort = ref<string>(props.filters.sort);

const sortOptions = [
    { value: 'latest', label: 'Terbaru' },
    { value: 'name', label: 'Nama A–Z' },
    { value: 'price_asc', label: 'Harga terendah' },
    { value: 'price_desc', label: 'Harga tertinggi' },
];

const description = computed(() =>
    props.collection.description ? stripHtml(props.collection.description) : '',
);

watch(sort, (value) => {
    router.get(
        shop.collection.url({ collection: props.collection.slug }),
        { sort: value },
        { preserveState: true, preserveScroll: true, replace: true },
    );
});
</script>

<template>
    <Head :title="collection.name" />

    <AppPageHeader
        class="lg:hidden"
        :title="collection.name"
        :back-href="home.url()"
        max-width-class="max-w-7xl"
    />

    <Container class="pt-4 pb-8 lg:pt-6">
        <h1 class="hidden text-xl font-semibold text-foreground lg:block">
            {{ collection.name }}
        </h1>
        <p
            v-if="description"
            class="line-clamp-2 text-sm text-muted-foreground lg:mt-1"
        >
            {{ description }}
        </p>

        <div class="mt-4 flex flex-wrap items-center justify-between gap-2">
            <label class="sr-only" for="collection-sort">Urutkan</label>
            <FilterSelect
                id="collection-sort"
                v-model="sort"
                :options="sortOptions"
                placeholder="Urutkan"
                class="sm:w-44"
            />
            <p
                v-if="products.data.length"
                class="shrink-0 text-xs text-muted-foreground tabular-nums"
            >
                {{ products.total }} produk
            </p>
        </div>

        <EmptyState
            v-if="!products.data.length"
            title="Tidak ada produk"
            illustration="catalog-empty"
        />

        <template v-else>
            <div
                class="mt-4 grid grid-cols-2 gap-x-3 gap-y-6 sm:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5"
            >
                <ProductCard
                    v-for="product in products.data"
                    :key="product.id"
                    :product="product"
                />
            </div>

            <PagePagination
                v-if="products.last_page > 1"
                :links="products.links"
            />
        </template>
    </Container>
</template>
