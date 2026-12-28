<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import { Smartphone } from 'lucide-vue-next';
import { computed } from 'vue';
import Card from '@/components/shop/card.vue';
import Container from '@/components/shop/container.vue';
import HeroCarousel from '@/components/shop/hero-carousel.vue';
import ProductRail from '@/components/shop/product-rail.vue';
import { Button } from '@/components/ui/button';
import { dashboard, login, register } from '@/routes';
import * as shop from '@/routes/shop';
import type { Brand, Category, Collection, Product } from '@/types/shop';

defineProps<{
    latestProducts: Product[];
    featuredProducts: Product[];
    promoProducts: Product[];
    featuredCollections: Collection[];
    categories: Category[];
    brands: Brand[];
}>();

const page = usePage();
const isGuest = computed(() => !page.props.auth.user);

const firstName = computed(() => {
    const user = page.props.auth.user as
        { first_name?: string; name?: string } | null | undefined;

    return user?.first_name ?? user?.name?.split(' ')[0] ?? '';
});

// Categories and brands share one shortcut: four columns across a phone,
// fixed columns from sm up, so both rows line up under each other.
const shortcutRow =
    'grid auto-cols-[calc((100%-2.25rem)/4)] grid-flow-col gap-3 overflow-x-auto [scrollbar-width:none] sm:auto-cols-[5.5rem] sm:gap-4 [&::-webkit-scrollbar]:hidden';
const shortcutItem = 'flex flex-col items-center gap-2 text-center';
const shortcutTile =
    'flex size-14 items-center justify-center overflow-hidden rounded-lg border border-border bg-card';
const shortcutLabel = 'line-clamp-2 text-xs text-foreground';

function brandShopUrl(brand: Brand): string {
    return shop.index.url({ query: { brand: brand.slug || String(brand.id) } });
}
</script>

<template>
    <Head title="Belanja online" />

    <div class="space-y-6 pt-4 pb-8 lg:space-y-8 lg:pt-6">
        <Container class="lg:hidden">
            <Card v-if="isGuest" content-class="p-3">
                <p class="text-sm text-muted-foreground">
                    Masuk untuk melacak pesananmu
                </p>
                <div class="mt-3 grid grid-cols-2 gap-3">
                    <Button as-child variant="outline">
                        <Link :href="login.url()">Masuk</Link>
                    </Button>
                    <Button as-child>
                        <Link :href="register.url()">Daftar</Link>
                    </Button>
                </div>
            </Card>

            <Card
                v-else
                content-class="flex items-center justify-between gap-3 px-4 py-3"
            >
                <div class="min-w-0">
                    <p class="truncate text-sm font-medium text-foreground">
                        {{ firstName }}
                    </p>
                    <p class="mt-1 text-xs text-muted-foreground">
                        Pesanan, alamat, dan pengaturan akun
                    </p>
                </div>
                <Link :href="dashboard.url()" class="om-action-primary">
                    Akun
                </Link>
            </Card>
        </Container>

        <Container v-if="categories.length">
            <nav :class="shortcutRow" aria-label="Kategori">
                <Link
                    v-for="category in categories"
                    :key="category.id"
                    :href="shop.category.url({ category: category.slug })"
                    :class="shortcutItem"
                >
                    <span :class="shortcutTile">
                        <img
                            v-if="category.thumbnail"
                            :src="category.thumbnail"
                            alt=""
                            class="size-full object-cover"
                            loading="lazy"
                        />
                        <Smartphone
                            v-else
                            class="size-5 text-muted-foreground"
                            aria-hidden="true"
                        />
                    </span>
                    <span :class="shortcutLabel">{{ category.name }}</span>
                </Link>
            </nav>
        </Container>

        <HeroCarousel :collections="featuredCollections" />

        <Container v-if="brands.length">
            <nav :class="shortcutRow" aria-label="Merek">
                <Link
                    v-for="brand in brands"
                    :key="brand.id"
                    :href="brandShopUrl(brand)"
                    :class="shortcutItem"
                >
                    <span :class="shortcutTile">
                        <img
                            v-if="brand.thumbnail"
                            :src="brand.thumbnail"
                            alt=""
                            class="size-full object-contain p-2"
                            loading="lazy"
                        />
                        <span
                            v-else
                            class="text-sm font-medium text-foreground"
                            aria-hidden="true"
                        >
                            {{ brand.name.slice(0, 2).toUpperCase() }}
                        </span>
                    </span>
                    <span :class="shortcutLabel">{{ brand.name }}</span>
                </Link>
            </nav>
        </Container>

        <ProductRail
            v-if="latestProducts.length"
            title="Baru datang"
            :href="shop.index.url({ query: { sort: 'latest' } })"
            :products="latestProducts"
        />

        <ProductRail
            v-if="promoProducts.length"
            title="Promo hari ini"
            :href="shop.index.url({ query: { promo: 1 } })"
            :products="promoProducts"
        />

        <ProductRail
            v-if="featuredProducts.length"
            title="Produk unggulan"
            :href="shop.index.url({ query: { featured: 1 } })"
            :products="featuredProducts"
        />
    </div>
</template>
