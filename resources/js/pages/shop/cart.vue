<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import { Trash2 } from 'lucide-vue-next';
import { computed } from 'vue';
import AppPageHeader from '@/components/shop/app-page-header.vue';
import Container from '@/components/shop/container.vue';
import CouponField from '@/components/shop/coupon-field.vue';
import EmptyState from '@/components/shop/empty-state.vue';
import QtyStepper from '@/components/shop/qty-stepper.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { useCart } from '@/composables/useCart';
import { useShop } from '@/composables/useShop';
import { formatMoney } from '@/lib/format';
import * as shop from '@/routes/shop';
import * as checkout from '@/routes/shop/checkout';
import type { Cart, CartContext, Product } from '@/types/shop';

const props = defineProps<{
    cart: Cart | null;
    cartContext: CartContext | null;
    couponCode?: string | null;
    /** Line id => units left, for lines that ask for more than is in stock. */
    shortages: Record<number, number>;
}>();

// App\Http\Controllers\Shop\CartController refuses more of one product.
const MAX_PER_LINE = 10;

const SHORTAGE_HINT =
    'Ada barang yang stoknya tidak cukup. Ubah jumlahnya atau hapus untuk melanjutkan.';

const page = usePage();
const shopContext = useShop();
const { taxLabel } = shopContext;
// The cart's money in the cart's own currency: the session's zone is only
// what browsing without a cart is priced in.
const currency = computed(
    () => props.cart?.currency_code ?? shopContext.currency.value,
);
const cartActions = useCart();

const isEmpty = computed(() => !props.cart || !props.cart.lines.length);

const hasShortage = computed(() => Object.keys(props.shortages).length > 0);

const itemCount = computed(
    () => props.cart?.lines.reduce((sum, line) => sum + line.quantity, 0) ?? 0,
);

const totalAmount = computed(
    () =>
        (props.cartContext?.subtotal ?? 0) -
        (props.cartContext?.discountTotal ?? 0),
);

function productSlug(
    purchasable: Cart['lines'][number]['purchasable'],
): string | null {
    if ('slug' in purchasable && typeof purchasable.slug === 'string') {
        return purchasable.slug;
    }

    if (
        'product' in purchasable &&
        typeof (purchasable as { product?: Product }).product?.slug === 'string'
    ) {
        return (purchasable as { product: Product }).product.slug;
    }

    return null;
}

function lineName(purchasable: Cart['lines'][number]['purchasable']): string {
    const ownName = 'name' in purchasable ? String(purchasable.name ?? '') : '';
    const parentName =
        'product' in purchasable
            ? String((purchasable as { product?: Product }).product?.name ?? '')
            : '';

    if (parentName && ownName && parentName !== ownName) {
        return `${parentName} — ${ownName}`;
    }

    return parentName || ownName;
}

function lineThumbnail(
    purchasable: Cart['lines'][number]['purchasable'],
): string | null {
    if (
        'thumbnail' in purchasable &&
        typeof purchasable.thumbnail === 'string' &&
        purchasable.thumbnail
    ) {
        return purchasable.thumbnail;
    }

    const ownImage = purchasable.images?.[0]?.url;

    if (typeof ownImage === 'string' && ownImage) {
        return ownImage;
    }

    if ('product' in purchasable) {
        const parent = (purchasable as { product?: Product }).product;

        return parent?.thumbnail ?? parent?.images?.[0]?.url ?? null;
    }

    return null;
}

function confirmClear(): void {
    if (window.confirm('Yakin ingin mengosongkan keranjang?')) {
        cartActions.clear(props.cart?.id ?? null);
    }
}
</script>

<template>
    <Head title="Keranjang" />

    <AppPageHeader
        class="lg:hidden"
        title="Keranjang"
        :end-label="isEmpty ? undefined : 'Kosongkan'"
        end-tone="muted"
        @end-click="confirmClear"
    >
        <template #title>
            Keranjang
            <span v-if="!isEmpty" class="font-normal text-muted-foreground">
                ({{ itemCount }})
            </span>
        </template>
    </AppPageHeader>

    <Container class="pt-4 pb-8 lg:py-8">
        <div class="hidden items-center justify-between lg:flex">
            <h1 class="text-xl font-semibold text-foreground">
                Keranjang
                <span v-if="!isEmpty" class="font-normal text-muted-foreground">
                    ({{ itemCount }})
                </span>
            </h1>
            <Button
                v-if="!isEmpty"
                type="button"
                variant="ghost"
                class="h-auto px-0 text-muted-foreground hover:bg-transparent hover:text-foreground"
                @click="confirmClear"
            >
                Kosongkan
            </Button>
        </div>

        <EmptyState
            v-if="isEmpty"
            title="Keranjang masih kosong"
            description="Yuk belanja dulu, produkmu muncul di sini."
            illustration="cart-empty"
            class="py-20"
        >
            <template #action>
                <Button as-child size="xl">
                    <Link :href="shop.index.url()"> Belanja sekarang </Link>
                </Button>
            </template>
        </EmptyState>

        <div v-else class="lg:mt-6 lg:grid lg:grid-cols-12 lg:gap-x-12">
            <Card class="gap-0 py-0 shadow-none lg:col-span-7">
                <CardContent class="p-0">
                    <ul role="list" class="divide-y divide-border">
                        <li
                            v-for="line in cart!.lines"
                            :key="line.id"
                            class="flex gap-3 p-4"
                        >
                            <div
                                class="size-[min(4rem,20vw)] shrink-0 overflow-hidden rounded-md bg-muted sm:size-18"
                            >
                                <img
                                    v-if="lineThumbnail(line.purchasable)"
                                    :src="lineThumbnail(line.purchasable)!"
                                    :alt="lineName(line.purchasable)"
                                    class="size-full object-cover object-center"
                                />
                            </div>

                            <div class="min-w-0 flex-1">
                                <div
                                    class="flex items-start justify-between gap-2"
                                >
                                    <div class="min-w-0">
                                        <h3
                                            class="line-clamp-2 text-sm font-medium text-foreground"
                                        >
                                            <Link
                                                v-if="
                                                    productSlug(
                                                        line.purchasable,
                                                    )
                                                "
                                                :href="
                                                    shop.product.url({
                                                        product: productSlug(
                                                            line.purchasable,
                                                        ) as string,
                                                    })
                                                "
                                            >
                                                {{ lineName(line.purchasable) }}
                                            </Link>
                                            <template v-else>
                                                {{ lineName(line.purchasable) }}
                                            </template>
                                        </h3>
                                        <p
                                            class="mt-1 text-xs text-muted-foreground tabular-nums"
                                        >
                                            {{
                                                formatMoney(
                                                    line.unit_price_amount,
                                                    currency,
                                                )
                                            }}
                                        </p>
                                    </div>

                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="icon"
                                        class="-mt-2 -mr-2 shrink-0 text-muted-foreground"
                                        aria-label="Hapus"
                                        @click="cartActions.remove(line.id)"
                                    >
                                        <Trash2 class="size-4" />
                                    </Button>
                                </div>

                                <div
                                    v-if="line.id in shortages"
                                    class="mt-1 flex flex-wrap items-center gap-x-2 text-xs font-medium text-destructive"
                                >
                                    <p>
                                        {{
                                            shortages[line.id] > 0
                                                ? `Stok tinggal ${shortages[line.id]}`
                                                : 'Stok habis'
                                        }}
                                    </p>
                                    <Button
                                        v-if="shortages[line.id] > 0"
                                        type="button"
                                        variant="link"
                                        size="sm"
                                        class="h-auto px-0 text-xs"
                                        @click="
                                            cartActions.update(
                                                line.id,
                                                shortages[line.id],
                                            )
                                        "
                                    >
                                        Ubah jadi {{ shortages[line.id] }}
                                    </Button>
                                </div>
                                <p
                                    v-else-if="line.quantity >= MAX_PER_LINE"
                                    class="mt-1 text-xs text-muted-foreground"
                                >
                                    Maksimal {{ MAX_PER_LINE }} per produk
                                </p>

                                <div
                                    class="mt-3 flex flex-wrap items-center justify-between gap-x-3 gap-y-2"
                                >
                                    <QtyStepper
                                        :model-value="line.quantity"
                                        :min="1"
                                        :max="MAX_PER_LINE"
                                        size="sm"
                                        @update:model-value="
                                            cartActions.update(line.id, $event)
                                        "
                                    />

                                    <p
                                        class="text-sm font-semibold text-om-navy tabular-nums"
                                    >
                                        {{
                                            formatMoney(
                                                line.unit_price_amount *
                                                    line.quantity,
                                                currency,
                                            )
                                        }}
                                    </p>
                                </div>
                            </div>
                        </li>
                    </ul>
                </CardContent>
            </Card>

            <aside class="mt-6 lg:col-span-5 lg:mt-0">
                <Card class="gap-4 p-4 shadow-none sm:p-5 lg:sticky lg:top-6">
                    <CardHeader class="p-0">
                        <CardTitle class="text-base font-semibold"
                            >Ringkasan</CardTitle
                        >
                    </CardHeader>
                    <CardContent class="flex flex-col gap-4 p-0">
                        <CouponField
                            :cart-id="cart?.id ?? null"
                            :coupon-code="couponCode"
                            :discount-total="cartContext?.discountTotal"
                        />
                        <dl
                            class="flex flex-col gap-2 text-sm [&_dd]:ml-auto [&_dt]:grow [&_dt]:basis-[min-content]"
                        >
                            <div
                                class="flex flex-wrap justify-between gap-x-4 text-muted-foreground"
                            >
                                <dt>Subtotal {{ taxLabel }}</dt>
                                <dd class="text-foreground tabular-nums">
                                    {{
                                        formatMoney(
                                            cartContext?.subtotal ?? 0,
                                            currency,
                                        )
                                    }}
                                </dd>
                            </div>
                            <div
                                v-if="
                                    cartContext && cartContext.discountTotal > 0
                                "
                                class="flex flex-wrap justify-between gap-x-4 text-muted-foreground"
                            >
                                <dt>Diskon</dt>
                                <dd class="text-om-success tabular-nums">
                                    −{{
                                        formatMoney(
                                            cartContext.discountTotal,
                                            currency,
                                        )
                                    }}
                                </dd>
                            </div>
                            <div
                                class="flex flex-wrap justify-between gap-x-4 text-muted-foreground"
                            >
                                <dt>Ongkir</dt>
                                <dd>Di checkout</dd>
                            </div>
                        </dl>
                        <!-- Phones read the total in the bar at the bottom. -->
                        <div
                            class="hidden items-baseline justify-between gap-3 border-t border-border pt-3 lg:flex"
                        >
                            <span class="text-sm font-medium text-foreground"
                                >Total</span
                            >
                            <span
                                class="text-base font-semibold text-foreground tabular-nums"
                            >
                                {{ formatMoney(totalAmount, currency) }}
                            </span>
                        </div>
                        <template v-if="hasShortage">
                            <p class="text-xs text-destructive">
                                {{ SHORTAGE_HINT }}
                            </p>
                            <Button
                                size="xl"
                                class="hidden w-full lg:flex"
                                disabled
                            >
                                Bayar
                            </Button>
                        </template>
                        <Button
                            v-else
                            as-child
                            size="xl"
                            class="hidden w-full lg:flex"
                        >
                            <Link :href="checkout.index.url()">
                                {{
                                    page.props.auth.user
                                        ? 'Bayar'
                                        : 'Masuk untuk bayar'
                                }}
                            </Link>
                        </Button>
                        <Button
                            as-child
                            variant="link"
                            size="sm"
                            class="hidden h-auto px-0 text-sm font-medium lg:inline-flex"
                        >
                            <Link :href="shop.index.url()">
                                Lanjut belanja
                            </Link>
                        </Button>
                    </CardContent>
                </Card>
            </aside>
        </div>
    </Container>

    <!-- Mobile sticky checkout bar -->
    <div
        v-if="!isEmpty"
        class="fixed inset-x-0 z-40 border-t border-border bg-card py-3 lg:hidden"
        style="
            bottom: calc(
                var(--om-bottom-nav-height) + env(safe-area-inset-bottom, 0px)
            );
        "
    >
        <Container class="flex flex-wrap items-center gap-x-3 gap-y-2">
            <div class="flex-auto">
                <p class="text-xs text-muted-foreground">
                    Total {{ taxLabel }}
                </p>
                <p class="text-base font-semibold text-foreground tabular-nums">
                    {{ formatMoney(totalAmount, currency) }}
                </p>
            </div>
            <Button
                v-if="hasShortage"
                size="xl"
                class="inline-flex shrink-0 px-5"
                disabled
            >
                Bayar
            </Button>
            <Button v-else as-child size="xl" class="inline-flex shrink-0 px-5">
                <Link :href="checkout.index.url()">
                    {{ page.props.auth.user ? 'Bayar' : 'Masuk & bayar' }}
                </Link>
            </Button>
        </Container>
    </div>

    <div v-if="!isEmpty" class="h-16 lg:hidden" aria-hidden="true" />
</template>
