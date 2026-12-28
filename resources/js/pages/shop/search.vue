<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { onUnmounted, ref, watch } from 'vue';
import AppPageHeader from '@/components/shop/app-page-header.vue';
import Container from '@/components/shop/container.vue';
import EmptyState from '@/components/shop/empty-state.vue';
import PagePagination from '@/components/shop/page-pagination.vue';
import ProductCard from '@/components/shop/product-card.vue';
import SearchField from '@/components/shop/search-field.vue';
import { Button } from '@/components/ui/button';
import { home } from '@/routes';
import { index as shopIndex, search as searchRoute } from '@/routes/shop';
import type { Product } from '@/types/shop';

type Paginated<T> = {
    data: T[];
    total: number;
    current_page: number;
    last_page: number;
    links: Array<{ url: string | null; label: string; active: boolean }>;
};

const props = defineProps<{
    query: string;
    products: Paginated<Product> | null;
}>();

const search = ref<string>(props.query);
let debounceId: number | undefined;

watch(
    () => props.query,
    (next) => {
        if (next !== search.value) {
            window.clearTimeout(debounceId);
            search.value = next;
        }
    },
);

watch(search, (value) => {
    window.clearTimeout(debounceId);

    const trimmed = value.trim();

    if (trimmed === props.query) {
        return;
    }

    debounceId = window.setTimeout(() => {
        router.get(searchRoute.url(), trimmed ? { q: trimmed } : {}, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    }, 300);
});

onUnmounted(() => {
    window.clearTimeout(debounceId);
});
</script>

<template>
    <Head :title="query ? `Cari: ${query}` : 'Cari'" />

    <AppPageHeader
        class="lg:hidden"
        title="Cari"
        :back-href="home.url()"
        max-width-class="max-w-7xl"
    />

    <Container class="pt-4 pb-8 lg:pt-6">
        <h1 class="hidden text-xl font-semibold text-foreground lg:block">
            <template v-if="query">
                Hasil pencarian untuk &ldquo;{{ query }}&rdquo;
            </template>
            <template v-else>Cari produk</template>
        </h1>

        <label class="sr-only" for="shop-search">Cari</label>
        <SearchField
            id="shop-search"
            v-model="search"
            placeholder="Contoh: kabel data"
            class="lg:hidden"
        />

        <EmptyState
            v-if="products === null"
            title="Mulai pencarian"
            description="Ketik minimal 2 karakter untuk mencari produk, merek, atau kategori"
            illustration="search-empty"
        />

        <EmptyState
            v-else-if="!products.data.length"
            :title="`Tidak ada hasil untuk “${query}”`"
            description="Periksa ejaan atau coba nama merek dan kategori lain"
            illustration="search-empty"
        >
            <template #action>
                <Button as-child variant="outline" size="xl">
                    <Link :href="shopIndex.url()">Lihat semua produk</Link>
                </Button>
            </template>
        </EmptyState>

        <template v-else>
            <p class="mt-4 text-xs text-muted-foreground tabular-nums">
                {{ products.total }} produk
            </p>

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
