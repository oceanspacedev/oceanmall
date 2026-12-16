<script setup lang="ts">
import { Link, router, usePage } from '@inertiajs/vue3';
import { Search, ShoppingCart, Bell, X } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';
import BrandIcon from '@/components/shop/brand-icon.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Separator } from '@/components/ui/separator';
import { useShop } from '@/composables/useShop';
import { dashboard, home, login, register } from '@/routes';
import { notifications as accountNotifications } from '@/routes/account';
import * as shop from '@/routes/shop';
import type { NavCategory } from '@/types/shop';

const page = usePage();
const { cartCount } = useShop();

function searchQueryFromUrl(url: string): string {
    const [path, queryString = ''] = url.split('?');

    if (path !== '/search') {
        return '';
    }

    return new URLSearchParams(queryString).get('q') ?? '';
}

const isOnSearchPage = computed(
    () => (page.url ?? '').split('?')[0] === '/search',
);

const searchQuery = ref<string>(searchQueryFromUrl(page.url ?? ''));

watch(
    () => page.url,
    (url) => {
        searchQuery.value = searchQueryFromUrl(url ?? '');
    },
);

const user = computed(() => page.props.auth.user);
const legal = computed(() => page.props.shop?.legal ?? null);
const unreadCount = computed(() =>
    Number(page.props.notificationsUnreadCount ?? 0),
);

const navCategories = computed<NavCategory[]>(
    () => page.props.shop?.nav_categories ?? [],
);

const searchPlaceholder = computed<string>(() => {
    const first = navCategories.value[0]?.name;

    return first
        ? `Cari brand, produk, atau ${first}…`
        : 'Cari brand, produk, atau kategori…';
});

const hasQuery = computed(() => searchQuery.value.trim().length > 0);

function submitSearch(): void {
    const q = searchQuery.value.trim();
    router.get(shop.search.url(), q ? { q } : {}, {
        preserveState: isOnSearchPage.value,
        preserveScroll: false,
    });
}

function clearSearch(): void {
    searchQuery.value = '';

    if (isOnSearchPage.value && searchQueryFromUrl(page.url ?? '') !== '') {
        router.get(
            shop.search.url(),
            {},
            { preserveState: true, preserveScroll: true, replace: true },
        );
    }
}
</script>

<template>
    <header
        class="sticky top-0 z-40 border-b border-border/80 bg-white/95 backdrop-blur-sm"
    >
        <!-- Desktop 28px navy utility strip -->
        <div class="hidden bg-[var(--om-navy)] text-white/80 lg:block">
            <div
                class="mx-auto flex h-7 max-w-7xl items-center justify-between gap-6 px-6 text-[11px] font-medium"
            >
                <nav
                    aria-label="Kategori cepat"
                    class="flex min-w-0 items-center gap-4"
                >
                    <Link
                        :href="shop.index.url()"
                        class="shrink-0 text-white/95 transition hover:text-white"
                    >
                        Semua Produk
                    </Link>
                    <Link
                        v-for="category in navCategories"
                        :key="category.id"
                        :href="shop.category.url({ category: category.slug })"
                        class="truncate text-white/75 transition hover:text-white"
                    >
                        {{ category.name }}
                    </Link>
                </nav>

                <div class="flex shrink-0 items-center gap-3 text-white/75">
                    <span>Pengiriman seluruh Indonesia</span>
                    <template v-if="legal">
                        <span class="h-3 w-px bg-white/20" aria-hidden="true" />
                        <a
                            :href="legal.support"
                            class="text-white/85 transition hover:text-white"
                        >
                            Bantuan
                        </a>
                    </template>
                </div>
            </div>
        </div>

        <!-- Mobile chrome -->
        <div
            class="flex items-center gap-2 px-3 lg:hidden"
            :style="{
                minHeight: 'var(--om-header-height)',
                paddingTop: '0.5rem',
                paddingBottom: '0.5rem',
            }"
        >
            <form class="min-w-0 flex-1" @submit.prevent="submitSearch">
                <label for="store-search-mobile" class="sr-only"
                    >Cari produk</label
                >
                <div
                    class="flex items-center overflow-hidden rounded-lg border border-zinc-200/90 bg-zinc-50/90 transition focus-within:border-[var(--om-navy)] focus-within:bg-white"
                >
                    <div class="relative min-w-0 flex-1">
                        <Search
                            class="pointer-events-none absolute top-1/2 left-3.5 size-4 -translate-y-1/2 text-zinc-400"
                            aria-hidden="true"
                        />
                        <Input
                            id="store-search-mobile"
                            v-model="searchQuery"
                            type="search"
                            :placeholder="searchPlaceholder"
                            class="h-10 border-0 bg-transparent pr-9 pl-10 text-[13px] shadow-none placeholder:text-zinc-400 focus-visible:ring-0 [&::-webkit-search-cancel-button]:hidden [&::-webkit-search-decoration]:hidden"
                        />
                        <Button
                            v-if="hasQuery"
                            type="button"
                            variant="ghost"
                            size="icon-sm"
                            class="absolute top-1/2 right-1.5 -translate-y-1/2 text-zinc-400 hover:bg-transparent hover:text-zinc-700"
                            aria-label="Hapus pencarian"
                            @click="clearSearch"
                        >
                            <X class="size-3.5" stroke-width="2.5" />
                        </Button>
                    </div>
                </div>
            </form>

            <Link
                v-if="user"
                :href="accountNotifications.url()"
                class="relative flex size-10 items-center justify-center rounded-lg text-zinc-700 transition hover:bg-zinc-100 hover:text-[var(--om-navy)]"
                aria-label="Notifikasi"
            >
                <Bell class="size-5" stroke-width="1.85" aria-hidden="true" />
                <Badge
                    v-if="unreadCount > 0"
                    variant="count"
                    class="absolute top-1 right-1"
                >
                    {{ unreadCount > 99 ? '99+' : unreadCount }}
                </Badge>
            </Link>

            <Link
                :href="shop.cart.url()"
                class="relative flex size-10 items-center justify-center rounded-lg text-zinc-700 transition hover:bg-zinc-100 hover:text-[var(--om-navy)]"
                aria-label="Keranjang"
            >
                <ShoppingCart
                    class="size-5"
                    stroke-width="1.85"
                    aria-hidden="true"
                />
                <Badge
                    v-if="cartCount > 0"
                    variant="count"
                    class="absolute top-1 right-1"
                >
                    {{ cartCount > 99 ? '99+' : cartCount }}
                </Badge>
            </Link>
        </div>

        <!-- Desktop main bar -->
        <div class="hidden lg:block">
            <div class="mx-auto flex h-16 max-w-7xl items-center gap-6 px-6">
                <Link
                    :href="home.url()"
                    class="inline-flex shrink-0 items-center gap-2"
                >
                    <BrandIcon class="h-8 w-8" />
                    <span
                        class="inline-flex items-baseline text-[1.3125rem] leading-none tracking-[-0.03em]"
                    >
                        <span class="font-extrabold text-[var(--om-navy)]"
                            >Ocean</span
                        ><span class="font-medium text-zinc-500">Mall</span>
                    </span>
                </Link>

                <form class="min-w-0 flex-1" @submit.prevent="submitSearch">
                    <label for="store-search-desktop" class="sr-only"
                        >Cari produk</label
                    >
                    <div
                        class="group flex h-10 items-center rounded-lg border border-zinc-200/90 bg-zinc-50/80 transition focus-within:border-[var(--om-navy)] focus-within:bg-white focus-within:ring-2 focus-within:ring-[var(--om-navy)]/10"
                    >
                        <Search
                            class="ml-3.5 size-4 shrink-0 text-zinc-400 transition group-focus-within:text-[var(--om-navy)]"
                            aria-hidden="true"
                        />
                        <div class="relative min-w-0 flex-1">
                            <Input
                                id="store-search-desktop"
                                v-model="searchQuery"
                                type="search"
                                :placeholder="searchPlaceholder"
                                class="h-10 border-0 bg-transparent pr-9 pl-2.5 text-[13px] text-foreground shadow-none placeholder:text-zinc-400 focus-visible:ring-0 [&::-webkit-search-cancel-button]:hidden [&::-webkit-search-decoration]:hidden"
                            />
                            <Button
                                v-if="hasQuery"
                                type="button"
                                variant="ghost"
                                size="icon-sm"
                                class="absolute top-1/2 right-1 -translate-y-1/2 text-zinc-400 hover:bg-transparent hover:text-zinc-700"
                                aria-label="Hapus pencarian"
                                @click="clearSearch"
                            >
                                <X class="size-3.5" stroke-width="2.5" />
                            </Button>
                        </div>
                        <button
                            type="submit"
                            class="mr-1 inline-flex h-8 shrink-0 cursor-pointer items-center rounded-md px-3 text-xs font-semibold transition"
                            :class="
                                hasQuery
                                    ? 'bg-[var(--om-navy)] text-white hover:bg-[var(--om-navy-hover)]'
                                    : 'text-zinc-500 hover:bg-zinc-200/70 hover:text-[var(--om-navy)]'
                            "
                            aria-label="Cari"
                        >
                            Cari
                        </button>
                    </div>
                </form>

                <div class="flex shrink-0 items-center gap-2">
                    <Link
                        v-if="user"
                        :href="accountNotifications.url()"
                        class="relative flex size-10 items-center justify-center rounded-lg text-zinc-700 transition hover:bg-zinc-100 hover:text-[var(--om-navy)]"
                        aria-label="Notifikasi"
                    >
                        <Bell
                            class="size-5"
                            stroke-width="1.85"
                            aria-hidden="true"
                        />
                        <Badge
                            v-if="unreadCount > 0"
                            variant="count"
                            class="absolute top-1 right-1"
                        >
                            {{ unreadCount > 99 ? '99+' : unreadCount }}
                        </Badge>
                    </Link>

                    <Link
                        :href="shop.cart.url()"
                        class="relative flex size-10 items-center justify-center rounded-lg text-zinc-700 transition hover:bg-zinc-100 hover:text-[var(--om-navy)]"
                        aria-label="Keranjang"
                    >
                        <ShoppingCart
                            class="size-5"
                            stroke-width="1.85"
                            aria-hidden="true"
                        />
                        <Badge
                            v-if="cartCount > 0"
                            variant="count"
                            class="absolute top-1 right-1"
                        >
                            {{ cartCount > 99 ? '99+' : cartCount }}
                        </Badge>
                    </Link>

                    <Separator
                        orientation="vertical"
                        class="mx-1 h-5 bg-zinc-200"
                    />

                    <template v-if="user">
                        <Button
                            as-child
                            variant="outline"
                            class="h-9 border-zinc-200 bg-white px-3.5 text-[13px] font-semibold text-zinc-800 hover:border-[var(--om-navy)]/40 hover:bg-zinc-50 hover:text-[var(--om-navy)]"
                        >
                            <Link :href="dashboard.url()">Akun</Link>
                        </Button>
                    </template>
                    <template v-else>
                        <Button
                            as-child
                            variant="ghost"
                            class="h-9 px-3 text-[13px] font-semibold text-zinc-700 hover:bg-zinc-100 hover:text-[var(--om-navy)]"
                        >
                            <Link :href="login.url()">Masuk</Link>
                        </Button>
                        <Button
                            as-child
                            class="h-9 bg-[var(--om-navy)] px-4 text-[13px] font-semibold text-white hover:bg-[var(--om-navy-hover)]"
                        >
                            <Link :href="register.url()">Daftar</Link>
                        </Button>
                    </template>
                </div>
            </div>
        </div>
    </header>
</template>
