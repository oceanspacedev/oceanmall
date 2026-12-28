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

    <Container class="pt-4 pb-8 lg:py-8">
        <div class="mx-auto max-w-xl">
            <!-- Unpaid: payment-first -->
            <template v-if="needsPayment">
                <header class="flex flex-col gap-1">
                    <!-- Phones read the title in the page header. -->
                    <h1
                        class="hidden text-xl font-semibold text-foreground lg:block"
                    >
                        Selesaikan pembayaran
                    </h1>
                    <p
                        class="flex flex-wrap items-center gap-1 text-sm text-muted-foreground"
                    >
                        Pesanan
                        <span class="font-medium text-foreground tabular-nums"
                            >#{{ order.number }}</span
                        >
                        <button
                            type="button"
                            class="inline-flex size-8 items-center justify-center rounded-md text-muted-foreground transition-colors duration-150 hover:bg-muted hover:text-foreground focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none"
                            :aria-label="
                                numberCopied
                                    ? 'Nomor pesanan tersalin'
                                    : 'Salin nomor pesanan'
                            "
                            @click="copyNumber"
                        >
                            <component
                                :is="numberCopied ? Check : Copy"
                                class="size-4"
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
                    <AlertDescription class="text-sm text-current">
                        {{ flashError || paymentError }}
                    </AlertDescription>
                </Alert>
                <Alert v-else-if="flashInfo" variant="info" class="mt-4">
                    <AlertDescription class="text-sm text-current">
                        {{ flashInfo }}
                    </AlertDescription>
                </Alert>

                <div class="mt-3">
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
                    class="mt-4 w-full"
                    :disabled="checkingPayment"
                    @click="syncPayment(false)"
                >
                    {{
                        checkingPayment
                            ? 'Mengecek…'
                            : 'Sudah bayar? Cek status'
                    }}
                </Button>
                <!-- The VA and QR panels say this themselves. -->
                <p
                    v-if="paymentAction?.kind === 'redirect' && !expired"
                    class="mt-3 text-center text-xs text-muted-foreground"
                >
                    Status dicek otomatis selama halaman ini terbuka
                </p>
                <p
                    v-if="!expired"
                    class="mt-3 text-center text-xs text-muted-foreground"
                >
                    Belum sempat bayar? Instruksi tetap tersimpan di detail
                    pesanan
                </p>

                <div class="mt-6 grid gap-3 sm:grid-cols-2">
                    <Button
                        as-child
                        :variant="expired ? 'default' : 'outline'"
                        size="xl"
                    >
                        <Link :href="ordersShow.url(order.public_id)">
                            Lihat pesanan
                        </Link>
                    </Button>
                    <Button as-child variant="outline" size="xl">
                        <Link :href="shop.index.url()">Lanjut belanja</Link>
                    </Button>
                </div>
            </template>

            <!-- Paid / no pending instructions -->
            <section
                v-else
                class="flex flex-col gap-6 rounded-lg border border-border bg-card p-5 text-card-foreground sm:p-8"
            >
                <div class="flex flex-col items-center gap-3 text-center">
                    <div
                        class="flex size-12 items-center justify-center rounded-full"
                        :class="
                            cancelled
                                ? 'bg-muted text-muted-foreground'
                                : paymentSetupFailed
                                  ? 'bg-om-warning-soft text-om-warning'
                                  : 'bg-om-success-soft text-om-success'
                        "
                    >
                        <X
                            v-if="cancelled"
                            class="size-6"
                            aria-hidden="true"
                        />
                        <Clock3
                            v-else-if="paymentSetupFailed"
                            class="size-6"
                            aria-hidden="true"
                        />
                        <Check
                            v-else
                            class="size-6"
                            aria-hidden="true"
                        />
                    </div>

                    <div class="flex flex-col gap-1">
                        <h1
                            class="text-xl font-semibold text-foreground sm:text-2xl"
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
                        <p class="text-sm text-muted-foreground">
                            <span class="font-medium text-foreground tabular-nums"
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

                <div class="flex flex-col gap-4">
                    <Alert v-if="flashSuccess" variant="success">
                        <AlertDescription class="text-sm text-current">
                            {{ flashSuccess }}
                        </AlertDescription>
                    </Alert>

                    <Alert
                        v-else-if="cancelled"
                        variant="info"
                        class="text-left"
                    >
                        <AlertDescription class="text-sm text-current">
                            Pesanan ini sudah dibatalkan, jadi tidak perlu
                            dibayar.
                        </AlertDescription>
                    </Alert>

                    <Alert
                        v-else-if="flashError"
                        variant="destructive"
                        class="text-left"
                    >
                        <AlertDescription class="text-sm text-current">
                            {{ flashError }}
                            <Link
                                :href="ordersShow.url(order.public_id)"
                                class="mt-2 block font-medium text-om-navy"
                            >
                                Bayar di detail pesanan
                            </Link>
                        </AlertDescription>
                    </Alert>

                    <Alert
                        v-else-if="paymentSetupFailed"
                        variant="warning"
                        class="text-left"
                    >
                        <AlertDescription class="text-sm text-current">
                            Instruksi pembayaran belum tersedia. Buka detail
                            pesanan untuk mencoba bayar lagi.
                            <Link
                                :href="ordersShow.url(order.public_id)"
                                class="mt-2 block font-medium text-om-navy"
                            >
                                Bayar di detail pesanan
                            </Link>
                        </AlertDescription>
                    </Alert>

                    <div
                        v-if="paymentAction?.kind === 'none'"
                        class="text-center"
                    >
                        <PaymentActionPanel :action="paymentAction" />
                    </div>

                    <div class="grid gap-3 sm:grid-cols-2">
                        <Button as-child size="xl">
                            <Link :href="ordersShow.url(order.public_id)">
                                Lihat pesanan
                            </Link>
                        </Button>
                        <Button as-child variant="outline" size="xl">
                            <Link :href="shop.index.url()">Lanjut belanja</Link>
                        </Button>
                    </div>
                </div>
            </section>
        </div>
    </Container>
</template>
