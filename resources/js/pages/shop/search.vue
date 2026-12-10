<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Search as SearchIcon } from 'lucide-vue-next';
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

    <Container class="py-6 sm:py-10">
        <div class="hidden lg:block">
            <h1 class="text-lg font-semibold tracking-tight text-foreground">
                <template v-if="query">
                    Hasil pencarian untuk &ldquo;{{ query }}&rdquo;
                </template>
                <template v-else>Cari produk</template>
            </h1>
        </div>

        <label class="sr-only" for="shop-search">Cari</label>
        <SearchField
            id="shop-search"
            v-model="search"
            placeholder="Cari brand, produk, atau kategori…"
            class="mt-0 max-w-xl lg:hidden"
        />

        <div class="mt-6 lg:mt-8">
            <EmptyState
                v-if="products === null"
                title="Mulai pencarian"
                description="Ketik minimal 2 karakter untuk mencari produk, brand, atau kategori."
                :icon="SearchIcon"
                class="py-10"
            />

            <EmptyState
                v-else-if="!products.data.length"
                :title="`Tidak ada hasil untuk “${query}”`"
                description="Periksa ejaan kata kunci atau coba cari nama brand dan kategori lain."
                :icon="SearchIcon"
            >
                <template #action>
                    <Button as-child variant="outline" size="xl">
                        <Link :href="shopIndex.url()">Lihat semua produk</Link>
                    </Button>
                </template>
            </EmptyState>

            <template v-else>
                <p class="mb-6 text-sm text-muted-foreground">
                    {{ products.total }} hasil untuk &ldquo;<span
                        class="font-medium text-foreground"
                        >{{ query }}</span
                    >&rdquo;
                </p>

                <div
                    class="grid grid-cols-2 gap-x-4 gap-y-8 sm:grid-cols-3 lg:grid-cols-4 xl:gap-x-6"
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
                    class="mt-8"
                />
            </template>
        </div>
    </Container>
</template>
