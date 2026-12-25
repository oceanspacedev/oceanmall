<script setup lang="ts">
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { BadgeCheck } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';
import AuthTextField from '@/components/auth/auth-text-field.vue';
import AppPageHeader from '@/components/shop/app-page-header.vue';
import Card from '@/components/shop/card.vue';
import Container from '@/components/shop/container.vue';
import PriceDisplay from '@/components/shop/price-display.vue';
import ProductCard from '@/components/shop/product-card.vue';
import QtyStepper from '@/components/shop/qty-stepper.vue';
import RatingStars from '@/components/shop/rating-stars.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Avatar, AvatarFallback } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card as UiCard, CardContent } from '@/components/ui/card';
import { Label } from '@/components/ui/label';
import { Separator } from '@/components/ui/separator';
import { Textarea } from '@/components/ui/textarea';
import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
import { useCart } from '@/composables/useCart';
import * as shop from '@/routes/shop';
import * as productReviews from '@/routes/shop/product/reviews';
import type { Product, VariantOptions } from '@/types/shop';

type ReviewItem = {
    id: number;
    rating: number;
    title: string | null;
    content: string | null;
    is_recommended: boolean;
    created_at: string | null;
    author_name: string;
};

const props = defineProps<{
    product: Product;
    variantOptions: VariantOptions | null;
    reviews: {
        items: ReviewItem[];
        averageRating: number;
        totalCount: number;
        breakdown: Record<number, number>;
    };
    canReview: boolean;
}>();

const page = usePage();
const cart = useCart();

const selectedOptions = ref<Record<number, number>>({});
const flatVariantId = ref<number | null>(null);
const quantity = ref<number>(1);
const adding = ref<boolean>(false);

const reviewForm = useForm({
    rating: 5,
    title: '',
    content: '',
    is_recommended: true,
});
const recommendedTouched = ref<boolean>(false);

watch(
    () => reviewForm.rating,
    (rating) => {
        if (!recommendedTouched.value) {
            reviewForm.is_recommended = rating >= 3;
        }
    },
);

const reviewError = computed(
    () => (page.props.errors as Record<string, string>)?.review,
);
const reviewFlashSuccess = computed(
    () => (page.props.flash as { success?: string } | undefined)?.success ?? null,
);
const isSignedIn = computed(
    () => Boolean((page.props.auth as { user?: unknown } | undefined)?.user),
);

const reportReasons = [
    'Spam atau iklan',
    'Bahasa kasar atau tidak pantas',
    'Tidak sesuai dengan produk',
] as const;
const reportingReviewId = ref<number | null>(null);
const selectedReportReason = ref<string>(reportReasons[0]);
const submittingReport = ref(false);

function startReportReview(reviewId: number): void {
    if (!isSignedIn.value) {
        router.visit('/login');

        return;
    }

    reportingReviewId.value = reportingReviewId.value === reviewId ? null : reviewId;
    selectedReportReason.value = reportReasons[0];
}

function submitReportReview(reviewId: number): void {
    submittingReport.value = true;
    router.post(
        `/shop/reviews/${reviewId}/report`,
        { reason: selectedReportReason.value },
        {
            preserveScroll: true,
            onSuccess: () => {
                reportingReviewId.value = null;
            },
            onFinish: () => {
                submittingReport.value = false;
            },
        },
    );
}

const reviewSort = ref<'highest' | 'newest' | 'lowest'>('highest');

const sortedReviews = computed(() => {
    const items = [...props.reviews.items];

    if (reviewSort.value === 'newest') {
        return items.sort((a, b) => {
            const aTime = a.created_at ? Date.parse(a.created_at) : 0;
            const bTime = b.created_at ? Date.parse(b.created_at) : 0;

            return bTime - aTime;
        });
    }

    if (reviewSort.value === 'lowest') {
        return items.sort((a, b) => {
            if (a.rating !== b.rating) {
return a.rating - b.rating;
}

            const aTime = a.created_at ? Date.parse(a.created_at) : 0;
            const bTime = b.created_at ? Date.parse(b.created_at) : 0;

            return bTime - aTime;
        });
    }

    return items.sort((a, b) => {
        if (a.rating !== b.rating) {
return b.rating - a.rating;
}

        const aTime = a.created_at ? Date.parse(a.created_at) : 0;
        const bTime = b.created_at ? Date.parse(b.created_at) : 0;

        return bTime - aTime;
    });
});

const reviewSortOptions = [
    { value: 'highest' as const, label: 'Tertinggi' },
    { value: 'newest' as const, label: 'Terbaru' },
    { value: 'lowest' as const, label: 'Terendah' },
];

const ratingLevels = [5, 4, 3, 2, 1] as const;

function breakdownPercent(rating: number): number {
    if (props.reviews.totalCount <= 0) {
return 0;
}

    const count = props.reviews.breakdown?.[rating] ?? 0;

    return Math.round((count / props.reviews.totalCount) * 100);
}

function authorInitials(name: string): string {
    const parts = name.trim().split(/\s+/).filter(Boolean);

    if (!parts.length) {
return 'P';
}

    if (parts.length === 1) {
return parts[0].slice(0, 2).toUpperCase();
}

    return (parts[0][0] + parts[1][0]).toUpperCase();
}

function submitReview(): void {
    reviewForm.post(productReviews.store.url({ product: props.product.slug }), {
        preserveScroll: true,
        onSuccess: () => {
            reviewForm.reset('title', 'content');
            reviewForm.rating = 5;
            reviewForm.is_recommended = true;
            recommendedTouched.value = false;
        },
    });
}

function formatReviewDate(value: string | null): string {
    if (!value) {
return '';
}

    return new Date(value).toLocaleDateString('id-ID', {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
    });
}

function formatAverageRating(value: number): string {
    return new Intl.NumberFormat('id-ID', {
        minimumFractionDigits: 1,
        maximumFractionDigits: 1,
    }).format(value);
}

const gallery = computed<string[]>(() => {
    const urls = [
        props.product.thumbnail,
        ...(props.product.images ?? []).map((image) => image.url),
    ].filter(
        (url): url is string => Boolean(url) && !url!.includes('placeholder'),
    );

    return [...new Set(urls)];
});

const activeImage = ref<string | null>(gallery.value[0] ?? null);

const hasVariants = computed<boolean>(() =>
    Boolean(props.variantOptions?.hasStructuredAttributes),
);

const hasFlatVariants = computed<boolean>(
    () => !hasVariants.value && (props.product.variants?.length ?? 0) > 0,
);

const anyVariants = computed<boolean>(
    () => hasVariants.value || hasFlatVariants.value,
);

const selectedVariantId = computed<number | null>(() => {
    if (hasFlatVariants.value) {
        return flatVariantId.value;
    }

    if (!props.variantOptions || !hasVariants.value) {
        return null;
    }

    const required = props.variantOptions.productOptions.length;

    if (Object.keys(selectedOptions.value).length !== required) {
        return null;
    }

    const key = Object.values(selectedOptions.value)
        .sort((a, b) => a - b)
        .join('-');

    return props.variantOptions.variantIndex[key] ?? null;
});

const selectedVariant = computed(() =>
    selectedVariantId.value && props.product.variants
        ? (props.product.variants.find(
              (v) => v.id === selectedVariantId.value,
          ) ?? null)
        : null,
);

// Before a variant is chosen, show the lowest variant price (same rule as
// the catalog card) instead of "Harga belum tersedia".
const lowestVariantPrice = computed(() => {
    const prices = (props.product.variants ?? [])
        .flatMap((variant) => variant.prices ?? [])
        .filter((price) => price && price.amount != null);

    if (prices.length === 0) {
        return null;
    }

    return [...prices].sort((a, b) => (a.amount ?? 0) - (b.amount ?? 0))[0];
});

const displayPrice = computed(
    () =>
        selectedVariant.value?.prices?.[0] ??
        props.product.prices?.[0] ??
        lowestVariantPrice.value ??
        undefined,
);

const salePercentage = computed<number | null>(() => {
    if (
        displayPrice.value?.amount == null ||
        !displayPrice.value.compare_amount ||
        displayPrice.value.compare_amount <= displayPrice.value.amount
    ) {
        return null;
    }

    return Math.round(
        ((displayPrice.value.compare_amount - displayPrice.value.amount) /
            displayPrice.value.compare_amount) *
            100,
    );
});

const outOfStock = computed<boolean>(() => {
    if (anyVariants.value) {
        if (selectedVariant.value) {
            return (
                selectedVariant.value.stock <= 0 &&
                !selectedVariant.value.allow_backorder
            );
        }

        return (props.product.variants ?? []).every(
            (variant) => variant.stock <= 0 && !variant.allow_backorder,
        );
    }

    const stock = (props.product as { stock?: number }).stock ?? 0;

    return stock <= 0 && !props.product.allow_backorder;
});

const maxQuantity = computed<number>(() => {
    let maxAllowed = 10;

    if (anyVariants.value && selectedVariant.value) {
        if (!selectedVariant.value.allow_backorder) {
            maxAllowed = Math.min(maxAllowed, selectedVariant.value.stock);
        }
    } else if (!anyVariants.value) {
        const stock = (props.product as { stock?: number }).stock ?? 0;

        if (!props.product.allow_backorder) {
            maxAllowed = Math.min(maxAllowed, stock);
        }
    }

    return Math.max(1, maxAllowed);
});

watch(selectedVariant, (variant) => {
    const url = variant?.thumbnail ?? variant?.images?.[0]?.url ?? null;

    if (url && !url.includes('placeholder')) {
        activeImage.value = url;
    }
});

watch(maxQuantity, (max) => {
    if (quantity.value > max) {
        quantity.value = max;
    }
});

const canAdd = computed(
    () =>
        !adding.value &&
        !outOfStock.value &&
        !(anyVariants.value && !selectedVariantId.value),
);

const ctaLabel = computed(() => {
    if (outOfStock.value) {
        return 'Stok habis';
    }

    if (adding.value) {
        return 'Menambahkan…';
    }

    if (anyVariants.value && !selectedVariantId.value) {
        return 'Pilih opsi dulu';
    }

    return 'Tambah ke keranjang';
});

function isOptionAvailable(attributeId: number, valueId: number): boolean {
    if (props.variantOptions?.variantMap) {
        const otherValues = Object.entries(selectedOptions.value)
            .filter(([attrId]) => Number(attrId) !== attributeId)
            .map(([, vId]) => vId);

        if (otherValues.length > 0) {
            const variants = Object.values(props.variantOptions.variantMap);

            return variants.some(
                (v) =>
                    (v.stock > 0 || v.allow_backorder) &&
                    v.values.includes(valueId) &&
                    otherValues.every((otherId) => v.values.includes(otherId)),
            );
        }
    }

    return (
        props.variantOptions?.availabilityMatrix[attributeId]?.[valueId] ?? true
    );
}

function selectOption(optionId: number, valueId: number): void {
    selectedOptions.value = { ...selectedOptions.value, [optionId]: valueId };
}

function optionModel(optionId: number): string {
    const value = selectedOptions.value[optionId];

    return value != null ? String(value) : '';
}

function onOptionToggle(optionId: number, value: unknown): void {
    if (typeof value !== 'string' || value === '') {
return;
}

    const parsed = Number(value);

    if (!Number.isFinite(parsed)) {
return;
}

    selectOption(optionId, parsed);
}

function addToCart(): void {
    if (!canAdd.value) {
return;
}

    adding.value = true;
    cart.add({
        product_id: props.product.id,
        variant_id: selectedVariantId.value,
        quantity: quantity.value,
    });
    setTimeout(() => (adding.value = false), 600);
}
</script>

<template>
    <Head :title="product.name" />

    <AppPageHeader
        class="lg:hidden"
        title="Detail produk"
        :back-href="shop.index.url()"
        max-width-class="max-w-7xl"
    />

    <Container class="pt-3 pb-4 lg:pt-6">
        <h1
            class="mb-4 hidden text-lg font-semibold tracking-tight text-foreground lg:block"
        >
            Detail produk
        </h1>

        <div class="lg:grid lg:grid-cols-2 lg:gap-x-10">
            <div>
                <div
                    class="relative aspect-square overflow-hidden rounded-md bg-muted"
                >
                    <img
                        v-if="activeImage"
                        :src="activeImage"
                        :alt="product.name"
                        class="size-full object-contain object-center p-3"
                    />
                    <Badge
                        v-if="salePercentage"
                        variant="sale"
                        class="absolute top-2 left-2 px-2 py-0.5 text-[11px] font-bold"
                    >
                        -{{ salePercentage }}%
                    </Badge>
                </div>

                <ToggleGroup
                    v-if="gallery.length > 1"
                    type="single"
                    :model-value="activeImage ?? undefined"
                    variant="outline"
                    :spacing="2"
                    class="mt-2.5 grid w-full grid-cols-4"
                    @update:model-value="
                        (value) => {
                            if (typeof value === 'string') activeImage = value;
                        }
                    "
                >
                    <ToggleGroupItem
                        v-for="url in gallery"
                        :key="url"
                        :value="url"
                        class="aspect-square h-auto min-w-0 overflow-hidden rounded-md bg-muted p-0 data-[state=on]:ring-2 data-[state=on]:ring-primary"
                        :aria-label="`Gambar produk`"
                    >
                        <img
                            :src="url"
                            alt=""
                            class="size-full object-contain object-center p-1"
                        />
                    </ToggleGroupItem>
                </ToggleGroup>
            </div>

            <div class="mt-4 lg:mt-0">
                <p
                    v-if="product.brand"
                    class="mb-1 text-[11px] tracking-wide text-muted-foreground uppercase"
                >
                    {{ product.brand.name }}
                </p>
                <h1
                    class="text-[17px] leading-snug font-semibold tracking-tight text-foreground"
                >
                    {{ product.name }}
                </h1>

                <Badge
                    v-if="outOfStock"
                    variant="warning"
                    class="mt-2 rounded-md text-[11px] font-semibold"
                >
                    Stok habis
                </Badge>

                <div class="mt-3">
                    <PriceDisplay :price="displayPrice ?? null" size="md" />
                </div>

                <div
                    v-if="hasVariants && variantOptions"
                    class="mt-5 flex flex-col gap-4"
                >
                    <div
                        v-for="option in variantOptions.productOptions"
                        :key="option.id"
                        class="flex flex-col gap-2"
                    >
                        <Label>{{ option.name }}</Label>
                        <ToggleGroup
                            type="single"
                            :model-value="optionModel(option.id) || undefined"
                            :variant="
                                option.type === 'colorpicker'
                                    ? 'default'
                                    : 'outline'
                            "
                            :spacing="2"
                            class="flex flex-wrap"
                            @update:model-value="
                                (value) => onOptionToggle(option.id, value)
                            "
                        >
                            <ToggleGroupItem
                                v-for="value in option.values"
                                :key="value.id"
                                :value="String(value.id)"
                                :disabled="
                                    !isOptionAvailable(option.id, value.id)
                                "
                                :title="value.value"
                                :class="
                                    option.type === 'colorpicker'
                                        ? 'size-8 min-w-8 rounded-full border-2 border-border p-0 data-[state=on]:border-primary data-[state=on]:ring-2 data-[state=on]:ring-primary/30'
                                        : 'h-auto min-h-9 max-w-full px-3 py-1.5 text-left text-[13px] font-medium wrap-anywhere whitespace-normal data-[state=on]:bg-primary data-[state=on]:text-primary-foreground'
                                "
                                :style="
                                    option.type === 'colorpicker' && value.key
                                        ? { backgroundColor: value.key }
                                        : undefined
                                "
                            >
                                <span
                                    v-if="option.type === 'colorpicker'"
                                    class="sr-only"
                                    >{{ value.value }}</span
                                >
                                <template v-else>{{ value.value }}</template>
                            </ToggleGroupItem>
                        </ToggleGroup>
                    </div>
                </div>

                <div
                    v-else-if="hasFlatVariants && product.variants?.length"
                    class="mt-5 flex flex-col gap-2"
                >
                    <Label>Varian</Label>
                    <ToggleGroup
                        type="single"
                        :model-value="flatVariantId ? String(flatVariantId) : undefined"
                        variant="outline"
                        :spacing="2"
                        class="flex flex-wrap"
                        @update:model-value="
                            (value) => {
                                if (typeof value === 'string' && value !== '') {
                                    flatVariantId = Number(value);
                                }
                            }
                        "
                    >
                        <ToggleGroupItem
                            v-for="v in product.variants"
                            :key="v.id"
                            :value="String(v.id)"
                            :disabled="v.stock <= 0 && !v.allow_backorder"
                            class="h-auto min-h-9 max-w-full px-3 py-1.5 text-left text-[13px] font-medium wrap-anywhere whitespace-normal data-[state=on]:bg-primary data-[state=on]:text-primary-foreground"
                        >
                            {{ v.name }}
                        </ToggleGroupItem>
                    </ToggleGroup>
                </div>

                <div class="mt-5 hidden items-center gap-3 lg:flex">
                    <QtyStepper v-model="quantity" :min="1" :max="maxQuantity" />

                    <Button
                        type="button"
                        size="xl"
                        class="flex-1"
                        :disabled="!canAdd"
                        @click="addToCart"
                    >
                        {{ ctaLabel }}
                    </Button>
                </div>

                <div v-if="product.description" class="mt-6">
                    <Separator class="mb-4" />
                    <h3 class="mb-2 text-sm font-medium text-foreground">
                        Deskripsi
                    </h3>
                    <div
                        class="prose prose-sm max-w-none text-[13px] leading-relaxed text-muted-foreground"
                        v-html="product.description"
                    />
                </div>
            </div>
        </div>

        <section class="mt-8">
            <Separator class="mb-5" />
            <h2 class="text-base font-semibold tracking-tight text-foreground">
                Ulasan pembeli
            </h2>

            <Alert
                v-if="reviewFlashSuccess"
                variant="success"
                class="mt-3 py-2 text-[12px]"
            >
                <AlertDescription class="text-[12px]">
                    {{ reviewFlashSuccess }}
                </AlertDescription>
            </Alert>

            <UiCard
                v-if="reviews.totalCount > 0"
                class="mt-3 gap-0 py-0 shadow-none"
            >
                <CardContent
                    class="grid gap-4 bg-muted/70 p-3.5 sm:grid-cols-[7.5rem_1fr] sm:gap-5 sm:p-4"
                >
                    <div
                        class="flex flex-col items-center justify-center text-center"
                    >
                        <p
                            class="text-[2rem] leading-none font-bold tracking-tight text-primary"
                        >
                            {{ formatAverageRating(reviews.averageRating) }}
                        </p>
                        <RatingStars
                            class="mt-2"
                            :value="reviews.averageRating"
                            size="md"
                        />
                        <p class="mt-1.5 text-[11px] text-muted-foreground">
                            {{ reviews.totalCount }} ulasan
                        </p>
                    </div>

                    <div class="flex flex-col gap-1.5">
                        <div
                            v-for="level in ratingLevels"
                            :key="level"
                            class="flex items-center gap-2"
                        >
                            <span
                                class="w-3 shrink-0 text-right text-[11px] font-medium text-muted-foreground"
                            >
                                {{ level }}
                            </span>
                            <div
                                class="h-1.5 flex-1 overflow-hidden rounded-sm bg-border"
                            >
                                <div
                                    class="h-full rounded-sm bg-primary"
                                    :style="{
                                        width: `${breakdownPercent(level)}%`,
                                    }"
                                />
                            </div>
                            <span
                                class="w-8 shrink-0 text-right text-[11px] text-muted-foreground tabular-nums"
                            >
                                {{ reviews.breakdown?.[level] ?? 0 }}
                            </span>
                        </div>
                    </div>
                </CardContent>
            </UiCard>

            <p v-else class="mt-2 text-sm text-muted-foreground">
                Belum ada ulasan yang disetujui
            </p>

            <template v-if="reviews.items.length">
                <Separator class="mt-4" />
                <div class="mt-3 flex items-center justify-between gap-3">
                    <p class="text-[12px] font-semibold text-foreground">
                        Semua ulasan
                    </p>
                    <ToggleGroup
                        type="single"
                        :model-value="reviewSort"
                        variant="outline"
                        :spacing="1"
                        size="sm"
                        @update:model-value="
                            (value) => {
                                if (
                                    value === 'highest' ||
                                    value === 'newest' ||
                                    value === 'lowest'
                                ) {
                                    reviewSort = value;
                                }
                            }
                        "
                    >
                        <ToggleGroupItem
                            v-for="option in reviewSortOptions"
                            :key="option.value"
                            :value="option.value"
                            class="h-7 px-2 text-[11px] font-semibold data-[state=on]:bg-primary data-[state=on]:text-primary-foreground"
                        >
                            {{ option.label }}
                        </ToggleGroupItem>
                    </ToggleGroup>
                </div>
            </template>

            <ul
                v-if="sortedReviews.length"
                role="list"
                class="mt-1 divide-y divide-border"
            >
                <li
                    v-for="review in sortedReviews"
                    :key="review.id"
                    class="py-4"
                >
                    <div class="flex gap-3">
                        <Avatar class="size-9 rounded-md">
                            <AvatarFallback
                                class="rounded-md bg-accent text-[11px] font-bold text-foreground"
                            >
                                {{ authorInitials(review.author_name) }}
                            </AvatarFallback>
                        </Avatar>
                        <div class="min-w-0 flex-1">
                            <div
                                class="flex flex-wrap items-center gap-x-2 gap-y-1"
                            >
                                <p
                                    class="text-[13px] font-semibold text-foreground"
                                >
                                    {{ review.author_name }}
                                </p>
                                <span
                                    v-if="review.is_recommended"
                                    class="inline-flex items-center gap-0.5 text-[10px] font-medium text-emerald-700"
                                >
                                    <BadgeCheck
                                        class="size-3"
                                        aria-hidden="true"
                                    />
                                    Direkomendasikan
                                </span>
                            </div>
                            <div class="mt-1 flex flex-wrap items-center gap-2">
                                <RatingStars :value="review.rating" />
                                <span class="text-[11px] text-muted-foreground">
                                    {{ formatReviewDate(review.created_at) }}
                                </span>
                                <button
                                    type="button"
                                    class="ml-auto text-[11px] font-medium text-muted-foreground underline-offset-2 hover:text-foreground hover:underline"
                                    @click="startReportReview(review.id)"
                                >
                                    Laporkan
                                </button>
                            </div>
                            <p
                                v-if="review.title"
                                class="mt-2 text-[13px] font-medium text-foreground"
                            >
                                {{ review.title }}
                            </p>
                            <p
                                v-if="review.content"
                                class="mt-1 text-[13px] leading-relaxed text-muted-foreground"
                            >
                                {{ review.content }}
                            </p>
                            <div
                                v-if="reportingReviewId === review.id"
                                class="mt-2.5 flex flex-wrap items-center gap-2 rounded-md border border-border bg-muted/40 p-2.5"
                            >
                                <select
                                    v-model="selectedReportReason"
                                    class="h-8 rounded border border-border bg-background px-2 text-[12px] text-foreground"
                                >
                                    <option
                                        v-for="reason in reportReasons"
                                        :key="reason"
                                        :value="reason"
                                    >
                                        {{ reason }}
                                    </option>
                                </select>
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="destructive"
                                    class="h-8 px-3 text-[12px]"
                                    :disabled="submittingReport"
                                    @click="submitReportReview(review.id)"
                                >
                                    {{ submittingReport ? 'Mengirim…' : 'Kirim laporan' }}
                                </Button>
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="ghost"
                                    class="h-8 px-2 text-[12px]"
                                    @click="reportingReviewId = null"
                                >
                                    Batal
                                </Button>
                            </div>
                        </div>
                    </div>
                </li>
            </ul>

            <p
                v-if="reviews.totalCount > reviews.items.length"
                class="mt-2 text-center text-[11px] text-muted-foreground"
            >
                Menampilkan {{ reviews.items.length }} dari
                {{ reviews.totalCount }} ulasan
            </p>

            <Card
                v-if="canReview"
                class="mt-5"
                :padded="false"
                content-class="p-4"
            >
                <form
                    class="flex flex-col gap-3"
                    @submit.prevent="submitReview"
                >
                    <h3 class="text-sm font-semibold text-foreground">
                        Tulis ulasan
                    </h3>
                    <Alert
                        v-if="reviewError"
                        variant="destructive"
                        class="py-2 text-[12px]"
                    >
                        <AlertTitle class="text-[13px]">
                            Ulasan belum terkirim
                        </AlertTitle>
                        <AlertDescription class="text-[12px]">
                            {{ reviewError }}
                        </AlertDescription>
                    </Alert>
                    <div>
                        <Label class="mb-1.5">Rating</Label>
                        <RatingStars
                            :value="reviewForm.rating"
                            size="lg"
                            interactive
                            @change="reviewForm.rating = $event"
                        />
                    </div>
                    <AuthTextField
                        id="review-title"
                        v-model="reviewForm.title"
                        label="Judul (opsional)"
                        :error="reviewForm.errors.title"
                    />
                    <div>
                        <Label for="review-content">Ulasan</Label>
                        <Textarea
                            id="review-content"
                            v-model="reviewForm.content"
                            rows="3"
                            class="mt-1.5 text-[13px]"
                            placeholder="Bagaimana pengalamanmu dengan produk ini?"
                            :aria-invalid="
                                Boolean(reviewForm.errors.content) || undefined
                            "
                        />
                        <p
                            v-if="reviewForm.errors.content"
                            class="mt-1 text-[12px] text-destructive"
                        >
                            {{ reviewForm.errors.content }}
                        </p>
                    </div>
                    <label class="inline-flex cursor-pointer items-center gap-2 text-[13px] text-foreground">
                        <input
                            v-model="reviewForm.is_recommended"
                            type="checkbox"
                            class="size-4 rounded border-border text-primary"
                            @change="recommendedTouched = true"
                        />
                        Saya merekomendasikan produk ini
                    </label>
                    <Button
                        type="submit"
                        size="xl"
                        class="self-start"
                        :disabled="reviewForm.processing"
                    >
                        Kirim ulasan
                    </Button>
                </form>
            </Card>
        </section>

        <section v-if="product.related_products?.length" class="mt-8">
            <Separator class="mb-5" />
            <h2
                class="mb-3 text-base font-semibold tracking-tight text-foreground"
            >
                Produk terkait
            </h2>
            <div
                class="grid grid-cols-2 gap-x-2.5 gap-y-4 sm:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5"
            >
                <ProductCard
                    v-for="related in product.related_products"
                    :key="related.id"
                    :product="related"
                />
            </div>
        </section>
    </Container>
    <div
        class="fixed inset-x-0 z-40 border-t border-border bg-card px-4 py-2.5 sm:px-6 lg:hidden"
        style="
            bottom: calc(
                var(--om-bottom-nav-height) + env(safe-area-inset-bottom, 0px)
            );
        "
    >
        <div class="mx-auto flex max-w-7xl items-center gap-2.5">
            <QtyStepper v-model="quantity" :min="1" :max="maxQuantity" />
            <Button
                type="button"
                size="xl"
                class="min-w-0 flex-1 px-3"
                :disabled="!canAdd"
                @click="addToCart"
            >
                {{ ctaLabel }}
            </Button>
        </div>
    </div>

    <div
        class="h-[calc(var(--om-control-height)+1.25rem)] lg:hidden"
        aria-hidden="true"
    />
</template>
