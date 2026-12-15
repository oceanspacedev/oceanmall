<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { BadgeCheck, Package, ShieldCheck } from 'lucide-vue-next';
import { computed } from 'vue';
import BrandIcon from '@/components/shop/brand-icon.vue';
import Container from '@/components/shop/container.vue';
import { home } from '@/routes';
import * as shop from '@/routes/shop';
import type {
    FooterPaymentMethod,
    FooterShippingCourier,
    LegalLinks,
    MobileAppLinks,
    NavCategory,
    StoreIdentity,
} from '@/types/shop';

const page = usePage();

const currentYear = new Date().getFullYear();

const footerCategories = computed<NavCategory[]>(
    () => page.props.shop?.footer_categories ?? [],
);

const paymentMethods = computed<FooterPaymentMethod[]>(
    () => page.props.shop?.payment_methods ?? [],
);

const shippingCouriers = computed<FooterShippingCourier[]>(
    () => page.props.shop?.shipping_couriers ?? [],
);

const legal = computed<LegalLinks | null>(() => page.props.shop?.legal ?? null);

const seller = computed<StoreIdentity | null>(
    () => page.props.shop?.seller ?? null,
);

const mobileApps = computed<MobileAppLinks | null>(
    () => page.props.shop?.mobile_apps ?? null,
);

const hasMobileApps = computed(() =>
    Boolean(mobileApps.value?.play_store || mobileApps.value?.app_store),
);

const sellerContact = computed(() =>
    [seller.value?.email, seller.value?.phone].filter(Boolean).join(' · '),
);

const footerGridClass = computed(() =>
    footerCategories.value.length
        ? 'lg:grid-cols-[minmax(0,1.4fr)_minmax(0,0.85fr)_minmax(0,0.95fr)_minmax(0,1.5fr)]'
        : 'lg:grid-cols-[minmax(0,1.4fr)_minmax(0,1fr)_minmax(0,1.5fr)]',
);

const trustPoints = [
    { label: 'Produk original', icon: BadgeCheck },
    { label: 'Pembayaran aman', icon: ShieldCheck },
    { label: 'Kirim ke seluruh Indonesia', icon: Package },
] as const;
</script>

<template>
    <footer
        aria-labelledby="footer-heading"
        class="mt-auto border-t border-border bg-card"
    >
        <h2 id="footer-heading" class="sr-only">Footer</h2>
        <Container>
            <div
                class="grid gap-10 py-10 sm:py-12 lg:gap-x-10 lg:gap-y-0 lg:py-14"
                :class="footerGridClass"
            >
                <!-- Brand -->
                <div>
                    <Link
                        :href="home.url()"
                        class="inline-flex items-center gap-2.5"
                    >
                        <BrandIcon class="h-9 w-9" />
                        <div class="flex flex-col">
                            <span
                                class="inline-flex items-baseline text-[1.3125rem] leading-none tracking-[-0.03em]"
                            >
                                <span
                                    class="font-extrabold text-[var(--om-navy)]"
                                    >Ocean</span
                                ><span class="font-medium text-zinc-500"
                                    >Mall</span
                                >
                            </span>
                            <span
                                class="mt-1 text-[10px] font-semibold tracking-wider text-muted-foreground uppercase"
                            >
                                Belanja Lebih Luas
                            </span>
                        </div>
                    </Link>
                    <p
                        class="mt-4 max-w-xs text-sm leading-6 text-muted-foreground"
                    >
                        Belanja gadget & lifestyle terpercaya. Produk original,
                        pengiriman ke seluruh Indonesia, pembayaran aman.
                    </p>
                    <p class="mt-5 text-sm text-foreground">
                        Pengiriman ke
                        <span class="font-semibold text-[var(--om-navy)]"
                            >seluruh Indonesia</span
                        >
                    </p>

                    <div v-if="hasMobileApps" class="mt-6">
                        <p class="text-xs font-semibold text-foreground">
                            Unduh Aplikasi
                        </p>
                        <div class="mt-2.5 flex flex-wrap items-center gap-2.5">
                            <a
                                v-if="mobileApps?.play_store"
                                :href="mobileApps.play_store"
                                target="_blank"
                                rel="noopener noreferrer"
                                aria-label="Dapatkan OceanMall di Google Play"
                                class="inline-block rounded-[6px] transition-opacity hover:opacity-85 focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:outline-none"
                            >
                                <img
                                    src="/images/badges/google-play.svg"
                                    alt="Dapatkan di Google Play"
                                    class="block h-10 w-auto"
                                    loading="lazy"
                                />
                            </a>
                            <a
                                v-if="mobileApps?.app_store"
                                :href="mobileApps.app_store"
                                target="_blank"
                                rel="noopener noreferrer"
                                aria-label="Download OceanMall di App Store"
                                class="inline-block rounded-[6px] transition-opacity hover:opacity-85 focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:outline-none"
                            >
                                <img
                                    src="/images/badges/app-store.svg"
                                    alt="Download di App Store"
                                    class="block h-10 w-auto"
                                    loading="lazy"
                                />
                            </a>
                        </div>
                    </div>
                </div>
                <div class="space-y-8">
                    <div>
                        <h3 class="text-sm font-bold text-foreground">
                            Belanja
                        </h3>
                        <ul role="list" class="mt-4 space-y-2.5">
                            <li>
                                <Link
                                    :href="shop.index.url()"
                                    class="text-sm text-muted-foreground hover:text-[var(--om-navy)]"
                                    >Semua produk</Link
                                >
                            </li>
                            <li>
                                <Link
                                    :href="shop.categories.url()"
                                    class="text-sm text-muted-foreground hover:text-[var(--om-navy)]"
                                    >Kategori</Link
                                >
                            </li>
                        </ul>
                    </div>

                    <div v-if="legal">
                        <h3 class="text-sm font-bold text-foreground">
                            Informasi
                        </h3>
                        <ul role="list" class="mt-4 space-y-2.5">
                            <li>
                                <a
                                    :href="legal.terms"
                                    class="text-sm text-muted-foreground hover:text-[var(--om-navy)]"
                                    >Syarat &amp; Ketentuan</a
                                >
                            </li>
                            <li>
                                <a
                                    :href="legal.privacy"
                                    class="text-sm text-muted-foreground hover:text-[var(--om-navy)]"
                                    >Kebijakan Privasi</a
                                >
                            </li>
                            <li>
                                <a
                                    :href="legal.returns"
                                    class="text-sm text-muted-foreground hover:text-[var(--om-navy)]"
                                    >Kebijakan Pengembalian</a
                                >
                            </li>
                            <li>
                                <a
                                    :href="legal.support"
                                    class="text-sm text-muted-foreground hover:text-[var(--om-navy)]"
                                    >Bantuan &amp; Kontak</a
                                >
                            </li>
                        </ul>
                    </div>
                </div>

                <div v-if="footerCategories.length">
                    <h3 class="text-sm font-bold text-foreground">Kategori</h3>
                    <ul role="list" class="mt-4 space-y-2.5">
                        <li
                            v-for="category in footerCategories"
                            :key="category.id"
                        >
                            <Link
                                :href="
                                    shop.category.url({
                                        category: category.slug,
                                    })
                                "
                                class="text-sm text-muted-foreground hover:text-[var(--om-navy)]"
                            >
                                {{ category.name }}
                            </Link>
                        </li>
                    </ul>
                </div>

                <!-- Commerce logos -->
                <div
                    v-if="paymentMethods.length || shippingCouriers.length"
                    class="space-y-7"
                >
                    <div v-if="paymentMethods.length">
                        <h3 class="text-sm font-bold text-foreground">
                            Metode Pembayaran
                        </h3>
                        <ul
                            class="mt-3 flex flex-wrap items-center gap-x-3.5 gap-y-3"
                        >
                            <li
                                v-for="method in paymentMethods"
                                :key="method.key"
                                class="flex h-7 items-center"
                                :title="method.title"
                            >
                                <img
                                    v-if="method.logo"
                                    :src="method.logo"
                                    :alt="method.title"
                                    class="h-6 w-auto max-w-[4.75rem] object-contain"
                                    loading="lazy"
                                />
                                <span
                                    v-else
                                    class="text-xs font-semibold text-foreground"
                                >
                                    {{ method.title }}
                                </span>
                            </li>
                        </ul>
                    </div>

                    <div v-if="shippingCouriers.length">
                        <h3 class="text-sm font-bold text-foreground">
                            Jasa Pengiriman
                        </h3>
                        <ul
                            class="mt-3 flex flex-wrap items-center gap-x-5 gap-y-3"
                        >
                            <li
                                v-for="courier in shippingCouriers"
                                :key="courier.code"
                                class="flex h-8 items-center"
                                :title="courier.label"
                            >
                                <img
                                    v-if="courier.logo"
                                    :src="courier.logo"
                                    :alt="courier.label"
                                    class="h-7 w-auto max-w-[5.5rem] object-contain"
                                    loading="lazy"
                                />
                                <span
                                    v-else
                                    class="text-xs font-semibold text-foreground"
                                >
                                    {{ courier.label }}
                                </span>
                            </li>
                        </ul>
                    </div>
                </div>
            </div>

            <div
                class="flex flex-col gap-4 border-t border-border py-6 sm:flex-row sm:items-center sm:justify-between"
            >
                <div class="space-y-1 text-sm text-muted-foreground">
                    <p>© {{ currentYear }} OceanMall. Hak cipta dilindungi.</p>
                    <address v-if="seller" class="text-xs not-italic">
                        Penjual:
                        <span class="font-semibold text-foreground">{{
                            seller.legal_name ?? seller.name
                        }}</span>
                        <template v-if="seller.address">
                            · {{ seller.address }}</template
                        >
                        <template v-if="sellerContact">
                            · {{ sellerContact }}</template
                        >
                    </address>
                </div>
                <ul
                    class="flex flex-wrap items-center gap-x-4 gap-y-2 text-sm text-muted-foreground"
                >
                    <li
                        v-for="point in trustPoints"
                        :key="point.label"
                        class="inline-flex items-center gap-1.5"
                    >
                        <component
                            :is="point.icon"
                            class="size-3.5 shrink-0 text-[var(--om-navy)]"
                            aria-hidden="true"
                        />
                        <span>{{ point.label }}</span>
                    </li>
                </ul>
            </div>
        </Container>
    </footer>
</template>
