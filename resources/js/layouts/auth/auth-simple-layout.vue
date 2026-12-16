<script lang="ts">
export type AuthIllustration =
    'intro-discover' | 'intro-checkout' | 'intro-delivery';
</script>

<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { ChevronLeft } from 'lucide-vue-next';
import { computed, onMounted, onUnmounted } from 'vue';
import BrandIcon from '@/components/shop/brand-icon.vue';
import { setForceLightMode } from '@/composables/useAppearance';
import { home } from '@/routes';

const BRAND_COPY: Record<
    AuthIllustration,
    { title: string; subtitle: string }
> = {
    'intro-discover': {
        title: 'Temukan favoritmu di OceanMall',
        subtitle:
            'Satu akun untuk pantau pesanan, simpan alamat, dan nikmati promo member.',
    },
    'intro-checkout': {
        title: 'Checkout lebih cepat, bayar lebih tenang',
        subtitle:
            'Satu akun untuk web dan aplikasi, keranjang dan pesananmu selalu sinkron.',
    },
    'intro-delivery': {
        title: 'Pantau pesananmu sampai tujuan',
        subtitle:
            'Status pembayaran dan pengiriman selalu ada di akun OceanMall-mu.',
    },
};

const props = withDefaults(
    defineProps<{
        title?: string;
        description?: string;
        actionLabel?: string;
        actionHref?: string;
        footerPrompt?: string;
        illustration?: AuthIllustration;
        brandTitle?: string;
        brandSubtitle?: string;
    }>(),
    {
        title: '',
        description: '',
        actionLabel: '',
        actionHref: '',
        footerPrompt: '',
        illustration: 'intro-discover',
        brandTitle: '',
        brandSubtitle: '',
    },
);

const page = usePage();
const legal = computed(() => page.props.shop?.legal ?? null);
const year = new Date().getFullYear();

const resolvedBrandTitle = computed(
    () => props.brandTitle || BRAND_COPY[props.illustration].title,
);
const resolvedBrandSubtitle = computed(
    () => props.brandSubtitle || BRAND_COPY[props.illustration].subtitle,
);

onMounted(() => {
    setForceLightMode(true);
});

onUnmounted(() => {
    setForceLightMode(false);
});
</script>

<template>
    <div
        class="storefront flex min-h-dvh flex-col bg-white font-sans text-foreground antialiased"
        style="color-scheme: light"
    >
        <header
            class="sticky top-0 z-30 border-b border-border/80 bg-white/95 backdrop-blur-sm"
        >
            <!-- Mobile: back, centred logo, spacer -->
            <div
                class="grid h-14 grid-cols-[44px_1fr_44px] items-center px-2 lg:hidden"
            >
                <Link
                    :href="home.url()"
                    class="flex size-11 items-center justify-center text-[var(--om-navy)]"
                    aria-label="Kembali ke beranda"
                >
                    <ChevronLeft class="size-5" stroke-width="2.25" />
                </Link>
                <Link
                    :href="home.url()"
                    class="inline-flex items-center justify-center gap-1.5"
                >
                    <BrandIcon class="h-6 w-6" />
                    <span
                        class="inline-flex items-baseline text-[1.0625rem] leading-none tracking-[-0.03em]"
                    >
                        <span class="font-extrabold text-[var(--om-navy)]"
                            >Ocean</span
                        ><span class="font-medium text-zinc-500">Mall</span>
                    </span>
                </Link>
                <span class="block size-11" aria-hidden="true" />
            </div>

            <!-- Desktop: same lockup as the store header -->
            <div
                class="mx-auto hidden h-16 max-w-6xl items-center justify-between gap-6 px-6 lg:flex"
            >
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

                <div class="flex items-center gap-4">
                    <a
                        v-if="legal"
                        :href="legal.support"
                        class="text-[13px] font-medium text-muted-foreground transition hover:text-[var(--om-navy)]"
                    >
                        Bantuan
                    </a>
                    <Link
                        v-if="actionLabel && actionHref"
                        :href="actionHref"
                        class="inline-flex h-9 items-center rounded-lg border border-border px-3.5 text-[13px] font-semibold text-[var(--om-navy)] transition hover:bg-muted/60"
                    >
                        {{ actionLabel }}
                    </Link>
                    <Link
                        v-else
                        :href="home.url()"
                        class="inline-flex h-9 items-center rounded-lg border border-border px-3.5 text-[13px] font-semibold text-[var(--om-navy)] transition hover:bg-muted/60"
                    >
                        Kembali ke toko
                    </Link>
                </div>
            </div>
        </header>

        <main class="flex flex-1 bg-white lg:items-center lg:bg-zinc-50/75">
            <div
                class="mx-auto w-full max-w-5xl px-4 py-6 lg:grid lg:grid-cols-[minmax(0,1fr)_440px] lg:items-center lg:gap-14 lg:px-6 lg:py-12"
            >
                <div
                    class="hidden lg:flex lg:flex-col lg:items-center lg:text-center"
                >
                    <img
                        :src="`/images/illustrations/${illustration}.svg`"
                        alt=""
                        aria-hidden="true"
                        class="w-72 max-w-full object-contain"
                    />
                    <h2
                        class="mt-6 max-w-sm text-[22px] leading-snug font-bold tracking-tight text-[var(--om-navy)]"
                    >
                        {{ resolvedBrandTitle }}
                    </h2>
                    <p
                        class="mt-2.5 max-w-sm text-sm leading-relaxed text-muted-foreground"
                    >
                        {{ resolvedBrandSubtitle }}
                    </p>
                </div>

                <div
                    class="mx-auto w-full max-w-md lg:max-w-none lg:rounded-2xl lg:border lg:border-border/80 lg:bg-white lg:p-8 lg:shadow-[0_1px_2px_rgba(10,42,107,0.04),0_10px_28px_rgba(10,42,107,0.05)]"
                >
                    <div class="mb-6">
                        <h1
                            v-if="title"
                            class="text-[22px] leading-tight font-bold tracking-tight text-[var(--om-navy)]"
                        >
                            {{ title }}
                        </h1>
                        <p
                            v-if="description"
                            class="mt-1.5 text-[13px] leading-relaxed text-muted-foreground"
                        >
                            {{ description }}
                        </p>
                    </div>

                    <slot />

                    <div
                        v-if="footerPrompt && actionLabel && actionHref"
                        class="mt-6 border-t border-border/70 pt-5 text-center text-[13px] text-muted-foreground"
                    >
                        {{ footerPrompt }}
                        <Link
                            :href="actionHref"
                            class="font-bold text-[var(--om-navy)] hover:underline"
                        >
                            {{ actionLabel }}
                        </Link>
                    </div>
                </div>
            </div>
        </main>

        <footer class="border-t border-border/60 bg-white py-4">
            <div
                class="mx-auto flex max-w-5xl flex-wrap items-center justify-center gap-x-4 gap-y-1 px-4 text-[12px] text-muted-foreground"
            >
                <span>&copy; {{ year }} OceanMall</span>
                <a
                    v-if="legal"
                    :href="legal.terms"
                    class="transition hover:text-[var(--om-navy)]"
                    >Syarat &amp; Ketentuan</a
                >
                <a
                    v-if="legal"
                    :href="legal.privacy"
                    class="transition hover:text-[var(--om-navy)]"
                    >Kebijakan Privasi</a
                >
                <a
                    v-if="legal"
                    :href="legal.support"
                    class="transition hover:text-[var(--om-navy)]"
                    >Bantuan</a
                >
            </div>
        </footer>
    </div>
</template>
