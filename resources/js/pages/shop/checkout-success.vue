<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { Check, Clock3, Copy, X } from 'lucide-vue-next';
import { computed, ref } from 'vue';
import AppPageHeader from '@/components/shop/app-page-header.vue';
import Container from '@/components/shop/container.vue';
import PaymentActionPanel from '@/components/shop/payment-action-panel.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import {
    usePaymentCountdown,
    usePaymentStatusPolling,
} from '@/composables/usePaymentDeadline';
import { formatMoney } from '@/lib/format';
import {
    expiredPaymentMessage,
    paymentActionDeadline,
} from '@/lib/payment-deadline';
import { show as ordersShow } from '@/routes/account/orders';
import * as shop from '@/routes/shop';
import type { PaymentAction } from '@/types/shop';

type OrderStatusLike = string | { value?: string; label?: string } | null;

type Order = {
    id: number;
    /** The code of the order's links. */
    public_id: string;
    number: string;
    price_amount: number;
    currency_code: string;
    status: OrderStatusLike;
    payment_status?: string;
};

const props = defineProps<{
    order: Order;
    paymentAction?: PaymentAction | null;
}>();

const page = usePage();
const flashError = computed(() => {
    const flash = page.props.flash as
        { error?: string; info?: string; success?: string } | undefined;

    return flash?.error ?? null;
});
const flashInfo = computed(() => {
    const flash = page.props.flash as
        { error?: string; info?: string; success?: string } | undefined;

    return flash?.info ?? null;
});
const flashSuccess = computed(() => {
    const flash = page.props.flash as
        { error?: string; info?: string; success?: string } | undefined;

    return flash?.success ?? null;
});
const paymentError = computed(
    () => (page.props.errors as Record<string, string> | undefined)?.payment,
);

// Something to do online before the order is processed.
const needsPayment = computed(
    () => Boolean(props.paymentAction) && props.paymentAction?.kind !== 'none',
);
// Instructions / QR / Redirect are confirmed by the provider: poll its status.
const canCheckStatus = computed(
    () =>
        props.paymentAction?.kind === 'instructions' ||
        props.paymentAction?.kind === 'qr' ||
        props.paymentAction?.kind === 'redirect',
);

const paymentStatus = computed(() => {
    const status = props.order.payment_status;

    if (typeof status === 'string') {
        return status;
    }

    return null;
});

const cancelled = computed(() => {
    const status = props.order.status;

    return (
        (typeof status === 'string' ? status : status?.value) === 'cancelled'
    );
});

const paymentSetupFailed = computed(
    () =>
        !cancelled.value &&
        !props.paymentAction &&
        paymentStatus.value !== undefined &&
        paymentStatus.value !== null &&
        paymentStatus.value !== 'paid',
);

const pageTitle = computed(() => {
    if (needsPayment.value) {
        return 'Selesaikan pembayaran';
    }

    if (cancelled.value) {
        return 'Pesanan dibatalkan';
    }

    return 'Pesanan dibuat';
});

const deadline = computed(() => paymentActionDeadline(props.paymentAction));
const countdown = usePaymentCountdown(() => deadline.value);
const expired = computed(() => countdown.value?.expired ?? false);

const checkingPayment = ref(false);
let recheckQueued = false;

function syncPayment(silent = false): void {
    if (!canCheckStatus.value) {
        return;
    }

    if (checkingPayment.value) {
        // The running check may have asked the provider before this moment (the buyer can pay
        // in another app meanwhile), so ask again once it is done.
        recheckQueued = recheckQueued || silent;

        return;
    }

    checkingPayment.value = true;
    router.post(
        `/account/orders/${props.order.public_id}/sync-payment`,
        { silent: silent ? 1 : 0 },
        {
            preserveScroll: true,
            // An automatic check keeps the page (and its polling) as it is.
            preserveState: silent,
            onFinish: (visit) => {
                checkingPayment.value = false;
                // A cancelled or interrupted check means the buyer moved on (retry, another page).
                const recheck =
                    recheckQueued && !visit.cancelled && !visit.interrupted;
                recheckQueued = false;

                if (recheck) {
                    syncPayment(true);
                }
            },
        },
    );
}

const numberCopied = ref(false);

function copyNumber(): void {
    navigator.clipboard.writeText(props.order.number).then(() => {
        numberCopied.value = true;
        setTimeout(() => (numberCopied.value = false), 2000);
    });
}

usePaymentStatusPolling(
    () => syncPayment(true),
    () => canCheckStatus.value,
    () => deadline.value,
);
</script>

<template>
    <Head :title="pageTitle" />

    <AppPageHeader
        class="lg:hidden"
        :title="pageTitle"
        :back-href="ordersShow.url(order.public_id)"
        max-width-class="max-w-7xl"
    />

    <Container class="py-8 sm:py-12">
        <div class="mx-auto max-w-xl">
            <!-- Unpaid: payment-first -->
            <template v-if="needsPayment">
                <header class="flex flex-col gap-1.5">
                    <h1
                        class="text-[22px] font-semibold tracking-tight text-foreground"
                    >
                        Selesaikan pembayaran
                    </h1>
                    <p
                        class="flex flex-wrap items-center gap-2 text-[13px] text-muted-foreground"
                    >
                        Pesanan
                        <span
                            class="font-mono font-medium text-foreground tabular-nums"
                            >#{{ order.number }}</span
                        >
                        <button
                            type="button"
                            class="inline-flex size-6 items-center justify-center rounded-md text-muted-foreground transition-colors duration-150 hover:bg-muted hover:text-foreground focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none"
                            :aria-label="
                                numberCopied
                                    ? 'Nomor pesanan tersalin'
                                    : 'Salin nomor pesanan'
                            "
                            @click="copyNumber"
                        >
                            <component
                                :is="numberCopied ? Check : Copy"
                                class="size-3.5 stroke-[1.5]"
                                aria-hidden="true"
                            />
                        </button>
                    </p>
                </header>

                <Alert
                    v-if="flashError || paymentError"
                    variant="destructive"
                    class="mt-4"
                >
                    <AlertDescription class="text-[13px] text-current">
                        {{ flashError || paymentError }}
                    </AlertDescription>
                </Alert>
                <Alert v-else-if="flashInfo" variant="info" class="mt-4">
                    <AlertDescription class="text-[13px] text-current">
                        {{ flashInfo }}
                    </AlertDescription>
                </Alert>

                <div class="mt-4">
                    <PaymentActionPanel
                        :action="paymentAction!"
                        :expired-message="expiredPaymentMessage(true, 'placed')"
                    />
                </div>

                <Button
                    v-if="canCheckStatus"
                    type="button"
                    size="xl"
                    :variant="expired ? 'outline' : 'default'"
                    class="mt-4 w-full rounded-lg"
                    :disabled="checkingPayment"
                    @click="syncPayment(false)"
                >
                    {{
                        checkingPayment
                            ? 'Mengecek…'
                            : 'Sudah bayar? Cek status'
                    }}
                </Button>
                <p
                    v-if="canCheckStatus && !expired"
                    class="mt-2 text-center text-[12px] text-muted-foreground"
                >
                    Status dicek otomatis selama halaman ini terbuka
                </p>

                <p
                    v-if="!expired"
                    class="mt-4 text-center text-[12px] text-muted-foreground"
                >
                    Belum sempat bayar? Instruksi tersimpan di
                    <Link
                        :href="ordersShow.url(order.public_id)"
                        class="font-medium text-[var(--om-navy)]"
                    >
                        detail pesanan
                    </Link>
                </p>

                <div class="mt-6 flex flex-col gap-3 sm:flex-row">
                    <Button
                        as-child
                        :variant="expired ? 'default' : 'outline'"
                        size="xl"
                        class="flex-1 rounded-lg"
                    >
                        <Link :href="ordersShow.url(order.public_id)">
                            Lihat pesanan
                        </Link>
                    </Button>
                    <Button
                        as-child
                        variant="outline"
                        size="xl"
                        class="flex-1 rounded-lg"
                    >
                        <Link :href="shop.index.url()">Lanjut belanja</Link>
                    </Button>
                </div>
            </template>

            <!-- Paid / no pending instructions -->
            <section
                v-else
                class="overflow-hidden rounded-xl border border-border bg-card text-card-foreground"
            >
                <div
                    class="flex flex-col items-center gap-3 p-6 text-center sm:p-8"
                >
                    <div
                        class="flex size-12 items-center justify-center rounded-full"
                        :class="
                            cancelled
                                ? 'bg-muted text-muted-foreground'
                                : paymentSetupFailed
                                  ? 'bg-[var(--om-warning-soft)] text-[var(--om-warning)]'
                                  : 'bg-[var(--om-success-soft)] text-[var(--om-success)]'
                        "
                    >
                        <X
                            v-if="cancelled"
                            class="size-6 stroke-[1.75]"
                            aria-hidden="true"
                        />
                        <Clock3
                            v-else-if="paymentSetupFailed"
                            class="size-6 stroke-[1.75]"
                            aria-hidden="true"
                        />
                        <Check
                            v-else
                            class="size-6 stroke-[1.75]"
                            aria-hidden="true"
                        />
                    </div>

                    <div class="flex flex-col gap-1">
                        <h1
                            class="text-[20px] font-semibold tracking-tight text-foreground sm:text-[22px]"
                        >
                            {{
                                cancelled
                                    ? 'Pesanan dibatalkan'
                                    : flashSuccess
                                      ? 'Pembayaran diterima'
                                      : paymentSetupFailed
                                        ? 'Pesanan dibuat, pembayaran belum siap'
                                        : 'Pesanan berhasil dibuat'
                            }}
                        </h1>
                        <p class="text-[13px] text-muted-foreground">
                            <span
                                class="font-mono font-medium text-foreground tabular-nums"
                                >#{{ order.number }}</span
                            >
                            ·
                            <span class="tabular-nums">{{
                                formatMoney(
                                    order.price_amount,
                                    order.currency_code,
                                )
                            }}</span>
                        </p>
                    </div>
                </div>

                <div class="border-t border-dashed border-input" />

                <div class="flex flex-col gap-4 p-6 sm:p-8">
                    <Alert v-if="flashSuccess" variant="success">
                        <AlertDescription class="text-[13px] text-current">
                            {{ flashSuccess }}
                        </AlertDescription>
                    </Alert>

                    <Alert
                        v-else-if="cancelled"
                        variant="info"
                        class="text-left"
                    >
                        <AlertDescription class="text-[13px] text-current">
                            Pesanan ini sudah dibatalkan, jadi tidak perlu
                            dibayar.
                        </AlertDescription>
                    </Alert>

                    <Alert
                        v-else-if="flashError"
                        variant="destructive"
                        class="text-left"
                    >
                        <AlertDescription class="text-[13px] text-current">
                            {{ flashError }}
                            <Link
                                :href="ordersShow.url(order.public_id)"
                                class="mt-2 block font-medium text-[var(--om-navy)]"
                            >
                                Bayar di detail pesanan →
                            </Link>
                        </AlertDescription>
                    </Alert>

                    <Alert
                        v-else-if="paymentSetupFailed"
                        variant="warning"
                        class="text-left"
                    >
                        <AlertDescription class="text-[13px] text-current">
                            Instruksi pembayaran belum tersedia. Buka detail
                            pesanan untuk mencoba bayar lagi.
                            <Link
                                :href="ordersShow.url(order.public_id)"
                                class="mt-2 block font-medium text-[var(--om-navy)]"
                            >
                                Bayar di detail pesanan →
                            </Link>
                        </AlertDescription>
                    </Alert>

                    <PaymentActionPanel
                        v-if="paymentAction?.kind === 'none'"
                        :action="paymentAction"
                    />

                    <div
                        class="flex flex-col gap-3 sm:flex-row sm:justify-center"
                    >
                        <Button as-child size="xl" class="rounded-lg sm:px-8">
                            <Link :href="ordersShow.url(order.public_id)">
                                Lihat pesanan
                            </Link>
                        </Button>
                        <Button
                            as-child
                            variant="outline"
                            size="xl"
                            class="rounded-lg sm:px-8"
                        >
                            <Link :href="shop.index.url()">Lanjut belanja</Link>
                        </Button>
                    </div>
                </div>
            </section>
        </div>
    </Container>
</template>
