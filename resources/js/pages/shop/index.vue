<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import AppPageHeader from '@/components/shop/app-page-header.vue';
import Container from '@/components/shop/container.vue';
import EmptyState from '@/components/shop/empty-state.vue';
import FilterSelect from '@/components/shop/filter-select.vue';
import PagePagination from '@/components/shop/page-pagination.vue';
import ProductCard from '@/components/shop/product-card.vue';
import SearchField from '@/components/shop/search-field.vue';
import { Button } from '@/components/ui/button';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { home } from '@/routes';
import * as shop from '@/routes/shop';
import type { Brand, Category, Product } from '@/types/shop';

type Paginated<T> = {
    data: T[];
    total: number;
    current_page: number;
    last_page: number;
    links: Array<{ url: string | null; label: string; active: boolean }>;
};

/** category / brand: the slug (the id when the row has none). */
type Filters = {
    search: string;
    category: string | null;
    brand: string | null;
    featured: boolean;
    promo: boolean;
    sort: string;
};

const props = defineProps<{
    products: Paginated<Product>;
    categories: Pick<Category, 'id' | 'name' | 'slug'>[];
    brands: Pick<Brand, 'id' | 'name' | 'slug'>[];
    filters: Filters;
}>();

const search = ref<string>(props.filters.search);
const sort = ref<string>(props.filters.sort);
const brand = ref<string>(props.filters.brand ?? '');

/** The tab without a category: no slug contains an asterisk. */
const ALL_CATEGORIES = '*';

/** The ?category= / ?brand= value of a filter choice. */
function filterRef(item: { id: number; slug?: string | null }): string {
    return item.slug || String(item.id);
}

let searchTimer: ReturnType<typeof setTimeout> | null = null;

// TabsTrigger ships a boxed, stretched pill (flex-1, border on four sides). These are
// underline tabs, so the box and the stretch are cleared and only the bottom edge shows.
const tabTriggerClass =
    'h-auto flex-none shrink-0 cursor-pointer rounded-none border-0 border-b-2 border-b-transparent bg-transparent px-0.5 pt-1 pb-2.5 text-[13px] font-medium text-muted-foreground shadow-none transition-colors hover:text-foreground focus-visible:border-b-primary focus-visible:ring-0 focus-visible:outline-none data-[state=active]:border-b-primary data-[state=active]:bg-transparent data-[state=active]:font-semibold data-[state=active]:text-[var(--om-navy)] data-[state=active]:shadow-none';

const brandOptions = computed(() => [
    { value: '', label: 'Semua merek' },
    ...props.brands.map((item) => ({
        value: filterRef(item),
        label: item.name,
    })),
]);

const sortOptions = [
    { value: 'latest', label: 'Terbaru' },
    { value: 'name', label: 'Nama A–Z' },
    { value: 'price_asc', label: 'Harga terendah' },
    { value: 'price_desc', label: 'Harga tertinggi' },
];

const hasActiveFilters = computed(
    () =>
        Boolean(props.filters.search) ||
        props.filters.category !== null ||
        props.filters.brand !== null ||
        props.filters.featured ||
        props.filters.promo,
);

const pageTitle = computed(() => {
    if (props.filters.promo) {
        return 'Promo hari ini';
    }

    if (props.filters.featured) {
        return 'Produk unggulan';
    }

    return 'Belanja';
});

watch(
    () => props.filters.brand,
    (value) => {
        brand.value = value ?? '';
    },
);

watch(
    () => props.filters.sort,
    (value) => {
        sort.value = value;
    },
);

watch(
    () => props.filters.search,
    (value) => {
        search.value = value;
    },
);

watch(sort, (value) => {
    if (value === props.filters.sort) {
        return;
    }

    applyFilters({ sort: value });
});

watch(brand, (value) => {
    const next = value === '' ? null : value;

    if (next === props.filters.brand) {
        return;
    }

    applyFilters({ brand: next });
});

watch(search, (value) => {
    if (searchTimer) {
        clearTimeout(searchTimer);
    }

    searchTimer = setTimeout(() => {
        if (value === props.filters.search) {
            return;
        }

        applyFilters({ search: value });
    }, 300);
});

function applyFilters(patch: Partial<Filters>): void {
    const next = {
        search:
            patch.search !== undefined ? patch.search : props.filters.search,
        category:
            patch.category !== undefined
                ? patch.category
                : props.filters.category,
        brand: patch.brand !== undefined ? patch.brand : props.filters.brand,
        sort: patch.sort !== undefined ? patch.sort : props.filters.sort,
    };

    router.get(
        shop.index.url(),
        {
            search: next.search || undefined,
            category: next.category ?? undefined,
            brand: next.brand ?? undefined,
            featured: props.filters.featured ? 1 : undefined,
            promo: props.filters.promo ? 1 : undefined,
            sort: next.sort,
        },
        { preserveState: true, preserveScroll: true, replace: true },
    );
}

function filterByCategory(category: string | null): void {
    applyFilters({ category });
}

function clearFilters(): void {
    if (searchTimer) {
        clearTimeout(searchTimer);
        searchTimer = null;
    }

    search.value = '';
    brand.value = '';
    router.get(
        shop.index.url(),
        {
            featured: props.filters.featured ? 1 : undefined,
            promo: props.filters.promo ? 1 : undefined,
            sort: props.filters.sort,
        },
        { preserveState: true, preserveScroll: true, replace: true },
    );
}
</script>

<template>
    <Head :title="pageTitle" />

    <AppPageHeader
        class="lg:hidden"
        :title="pageTitle"
        :back-href="home.url()"
        max-width-class="max-w-7xl"
    />

    <Container class="pt-3 pb-8 lg:pt-6">
        <div class="mb-4 hidden lg:block">
            <h1 class="text-lg font-semibold tracking-tight text-foreground">
                {{ pageTitle }}
            </h1>
        </div>

        <SearchField
            v-model="search"
            placeholder="Cari di katalog…"
            class="lg:hidden"
        />

        <Tabs
            v-if="categories.length"
            :model-value="filters.category ?? ALL_CATEGORIES"
            class="mt-3 lg:mt-0"
            @update:model-value="
                (v) => filterByCategory(v === ALL_CATEGORIES ? null : String(v))
            "
        >
            <TabsList
                class="h-auto w-full [scrollbar-width:none] justify-start gap-5 overflow-x-auto rounded-none border-b border-border bg-transparent p-0 [&::-webkit-scrollbar]:hidden"
                aria-label="Kategori"
            >
                <TabsTrigger :value="ALL_CATEGORIES" :class="tabTriggerClass">
                    Semua
                </TabsTrigger>
                <TabsTrigger
                    v-for="cat in categories"
                    :key="cat.id"
                    :value="filterRef(cat)"
                    :class="tabTriggerClass"
                >
                    {{ cat.name }}
                </TabsTrigger>
            </TabsList>
        </Tabs>

        <!-- One compact toolbar: merek + sort + count -->
        <div class="mt-3 flex flex-wrap items-center gap-2">
            <label class="sr-only" for="shop-brand">Merek</label>
            <FilterSelect
                id="shop-brand"
                v-model="brand"
                :options="brandOptions"
                placeholder="Merek"
            />

            <label class="sr-only" for="shop-sort">Urutkan</label>
            <FilterSelect
                id="shop-sort"
                v-model="sort"
                :options="sortOptions"
                placeholder="Urutkan"
            />

            <p class="ml-auto text-[12px] text-muted-foreground">
                <span class="font-semibold text-foreground tabular-nums">{{
                    products.total
                }}</span>
                produk
                <Button
                    v-if="hasActiveFilters"
                    type="button"
                    variant="link"
                    size="sm"
                    class="ml-2 h-auto px-0 text-[12px] font-semibold"
                    @click="clearFilters"
                >
                    Reset
                </Button>
            </p>
        </div>

        <EmptyState
            v-if="!products.data.length"
            title="Produk tidak ditemukan"
            description="Coba ubah pencarian atau filter."
            :illustration="hasActiveFilters ? 'search-empty' : 'catalog-empty'"
            :action-label="hasActiveFilters ? 'Reset filter' : undefined"
            @action="clearFilters"
        />

        <template v-else>
            <div
                class="mt-4 grid grid-cols-2 gap-x-2.5 gap-y-4 sm:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5"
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
