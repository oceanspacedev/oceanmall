<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import OrderStatusBadge from '@/components/account/order-status-badge.vue';
import BundleItems from '@/components/shop/bundle-items.vue';
import PaymentActionPanel from '@/components/shop/payment-action-panel.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    usePaymentCountdown,
    usePaymentStatusPolling,
} from '@/composables/usePaymentDeadline';
import { courierTitle } from '@/lib/courier';
import { formatMoney } from '@/lib/format';
import { formatNotificationDateTime } from '@/lib/notifications';
import {
    expiredPaymentMessage,
    paymentActionDeadline,
} from '@/lib/payment-deadline';
import { paidAfterRefunds } from '@/lib/refunds';
import { cn } from '@/lib/utils';
import * as shop from '@/routes/shop';
import type { BundleItem, PaymentAction } from '@/types/shop';

type OrderShipping = {
    price?: number | null;
    carrier?: { name?: string | null } | null;
};

type OrderItem = {
    id: number;
    name: string;
    sku: string | null;
    quantity: number;
    unit_price_amount: number;
    thumbnail_url?: string | null;
    product_slug?: string | null;
    /** Units of each component in one bundle; null when the item is no bundle. */
    bundle_items?: BundleItem[] | null;
    product?: {
        slug?: string;
        thumbnail?: string | null;
        images?: Array<{ url: string }>;
        product?: {
            slug?: string;
            thumbnail?: string | null;
            images?: Array<{ url: string }>;
        } | null;
    } | null;
};

type Address = {
    full_name?: string | null;
    first_name?: string | null;
    last_name?: string | null;
    street_address?: string | null;
    street_address_plus?: string | null;
    city: string;
    postal_code: string;
    country?: { name?: string } | null;
    country_name?: string | null;
};

type Order = {
    id: number;
    /** The code of the order's links. */
    public_id: string;
    number: string;
    created_at: string;
    status: string;
    payment_status: string;
    shipping_status: string;
    price_amount: number;
    tax_amount: number | null;
    currency_code: string;
    items: OrderItem[];
    shipping_address: Address | null;
    shipping_option?: OrderShipping | null;
};

type TrackingEvent = {
    description: string;
    datetime: string | null;
    location: string | null;
};

type Shipment = {
    id: number;
    inventory_name: string | null;
    status: string;
    is_superseded?: boolean;
    awaiting_pickup?: boolean;
    awb: string | null;
    tracking_number: string | null;
    carrier: string | null;
    service: string | null;
    carrier_logo?: string | null;
    cost: number;
    currency: string;
    can_track?: boolean;
    tracking_history: TrackingEvent[];
};

type PaymentProofItem = {
    id: number;
    status: string;
    original_name: string;
    sender_name?: string | null;
    sender_bank?: string | null;
    transfer_amount?: number | null;
    verification_notes?: string | null;
    created_at?: string | null;
    file_url: string;
};

type ReturnRequestItem = {
    id: number;
    status: string;
    reason: string;
    description?: string | null;
    items: Array<{ order_item_id: number; name?: string; qty: number }>;
    resolution_notes?: string | null;
    evidence_urls: string[];
    created_at?: string | null;
};

const props = defineProps<{
    order: Order;
    shipments: Shipment[];
    paymentAction?: PaymentAction | null;
    canRetryPayment?: boolean;
    canCancel?: boolean;
    canRequestReturn?: boolean;
    /** Order item id => units a new return can still claim. */
    returnableQuantities?: Record<number, number>;
    canUploadPaymentProof?: boolean;
    isCod?: boolean;
    paymentProofs?: PaymentProofItem[];
    returnRequests?: ReturnRequestItem[];
    refundedTotal?: number;
    refundDue?: number;
    awaitingPickup?: boolean;
    /** A cancelled order's VA or QR its provider still takes money for, until then. */
    openChargeUntil?: string | null;
    /** Money that arrived for this order and could not pay it, until staff settle it, per currency. */
    unusablePayments?: { amount: number; currency: string }[];
    summary?: {
        subtotal: number;
        discount: number;
        tax: number;
        tax_inclusive: boolean;
        shipping: number;
        total: number;
    };
}>();

const page = usePage();
const paymentError = computed(
    () => (page.props.errors as Record<string, string> | undefined)?.payment,
);
const retryingPayment = ref(false);
// Online payment step is pending (manual / COD orders show an offline info card instead).
const pendingPayment = computed<PaymentAction | null>(() =>
    props.paymentAction && props.paymentAction.kind !== 'none'
        ? props.paymentAction
        : null,
);
const paymentDeadline = computed(() =>
    paymentActionDeadline(pendingPayment.value),
);
const paymentCountdown = usePaymentCountdown(() => paymentDeadline.value);
const paymentNeedsRenewal = computed<boolean>(() => {
    const action = pendingPayment.value;

    if (!action) {
        return true;
    }

    const data = action.data ?? {};

    if (action.kind === 'redirect') {
        const url = data.url;

        if (typeof url !== 'string' || url.trim() === '') {
            return true;
        }
    } else if (action.kind === 'instructions' || action.kind === 'qr') {
        const hasPayload =
            (typeof data.virtual_account_number === 'string' &&
                data.virtual_account_number.trim() !== '') ||
            (typeof data.qris_string === 'string' &&
                data.qris_string.trim() !== '') ||
            (typeof data.payment_url === 'string' &&
                data.payment_url.trim() !== '');

        if (!hasPayload) {
            return true;
        }
    } else if (action.kind === 'client_secret') {
        const secret = data.client_secret;

        if (typeof secret !== 'string' || secret.trim() === '') {
            return true;
        }
    }

    return paymentCountdown.value?.expired ?? false;
});
const statusOrder = computed(() => ({
    ...props.order,
    awaiting_pickup: props.awaitingPickup,
    is_cod: props.isCod,
}));
const offlinePayment = computed<PaymentAction | null>(() =>
    props.order.status !== 'cancelled' &&
    props.order.payment_status !== 'paid' &&
    props.paymentAction?.kind === 'none'
        ? props.paymentAction
        : null,
);
const offlinePaymentTitle = computed<string | null>(() => {
    const title = offlinePayment.value?.data?.title;

    return typeof title === 'string' && title.trim() !== ''
        ? title.trim()
        : null;
});
// Instructions / QR are confirmed by the provider: offer a status check.
const canCheckStatus = computed(
    () =>
        props.paymentAction?.kind === 'instructions' ||
        props.paymentAction?.kind === 'qr' ||
        props.paymentAction?.kind === 'redirect',
);
const checkingPayment = ref(false);
let recheckQueued = false;
const shippingPrice = computed(
    () =>
        props.summary?.shipping ??
        (props.shipments.length > 0
            ? props.shipments.reduce((sum, s) => sum + s.cost, 0)
            : (props.order.shipping_option?.price ?? 0)),
);
// After staff split a parcel over two warehouses, what each now costs the store is not what the
// buyer paid: two lines of Rp11.000 stood under one "Ongkir Rp11.000".
const parcelsAddUp = computed(
    () =>
        props.shipments.reduce((sum, s) => sum + s.cost, 0) ===
        shippingPrice.value,
);
const itemsTotal = computed(
    () =>
        props.summary?.subtotal ??
        props.order.price_amount -
            (props.order.tax_amount ?? 0) -
            shippingPrice.value,
);
const paidAfterRefund = computed(() =>
    paidAfterRefunds(
        props.order.payment_status,
        props.order.price_amount,
        props.refundedTotal ?? 0,
    ),
);
const cancellingOrder = ref(false);
const cancelReason = ref('');
const showCancelForm = ref(false);
const cancelError = ref<string | null>(null);

const proofFile = ref<File | null>(null);
const proofSenderName = ref('');
const proofSenderBank = ref('');
const proofAmount = ref<number | ''>(props.order.price_amount);
const uploadingProof = ref(false);
const proofError = ref<string | null>(null);
const proofAmountError = ref<string | null>(null);

const showReturnForm = ref(false);
const returnReason = ref('Barang rusak / cacat');
const returnDescription = ref('');
const returnEvidence = ref<File[]>([]);
const returnSubmitting = ref(false);
const returnError = ref<string | null>(null);
// What is left of a line to return: units of it not yet in another return.
function returnableOf(item: { id: number }): number {
    return props.returnableQuantities?.[item.id] ?? 0;
}

const returnableItems = computed(() =>
    props.order.items.filter((item) => returnableOf(item) > 0),
);

// What the buyer typed, per line. A line they left alone offers all that is left of it, which
// grows when a parcel arrives while the page is open; a figure they typed stays.
const typedQuantities = ref<Record<number, number | string>>({});

function returnQuantityOf(item: { id: number }): number | string {
    return typedQuantities.value[item.id] ?? returnableOf(item);
}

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

function thumbnail(item: OrderItem): string | null {
    return (
        item.thumbnail_url ??
        item.product?.thumbnail ??
        item.product?.images?.[0]?.url ??
        item.product?.product?.thumbnail ??
        item.product?.product?.images?.[0]?.url ??
        null
    );
}

function itemProductSlug(item: OrderItem): string | null {
    return (
        item.product_slug ??
        item.product?.slug ??
        item.product?.product?.slug ??
        null
    );
}

function formatDate(value: string): string {
    return new Date(value).toLocaleDateString('id-ID', {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
    });
}

// Same customer wording as the app (mobile/lib/format.ts STATUS_LABELS).
const SHIPMENT_STATUS_LABELS: Record<string, string> = {
    pending: 'Menunggu',
    labeled: 'Menunggu penjemputan',
    picked_up: 'Dijemput kurir',
    in_transit: 'Dalam perjalanan',
    delivered: 'Tiba di tujuan',
    delivery_failed: 'Pengiriman gagal',
    returned: 'Dikembalikan',
    cancelled: 'Dibatalkan',
};

const PROOF_STATUS_LABELS: Record<string, string> = {
    pending: 'Menunggu verifikasi',
    approved: 'Disetujui',
    rejected: 'Ditolak',
};

/** What a return holds, as an order can come back in part. */
function returnedLines(request: ReturnRequestItem): string {
    return request.items
        .filter((item) => item.name)
        .map((item) => `${item.qty} × ${item.name}`)
        .join(', ');
}

const RETURN_STATUS_LABELS: Record<string, string> = {
    requested: 'Diajukan',
    approved: 'Disetujui',
    rejected: 'Ditolak',
    received: 'Diterima toko',
    restocked: 'Diterima toko',
    refunded: 'Dana dikembalikan',
};

function formatShipmentStatus(value: string): string {
    return (
        SHIPMENT_STATUS_LABELS[value.toLowerCase()] ??
        value
            .replace(/[-_]/g, ' ')
            .replace(/\b\w/g, (letter) => letter.toUpperCase())
    );
}

/** Named as at checkout. */
function shipmentCourier(shipment: Shipment): string {
    return courierTitle({
        carrier_name: shipment.carrier,
        service_name: shipment.service,
    });
}

const trackingShipmentId = ref<number | null>(null);
const trackingError = ref<{ id: number; message: string } | null>(null);
const showReceivedForm = ref(false);
const confirmingReceived = ref(false);
const receivedError = ref<string | null>(null);

const canConfirmReceived = computed(() => {
    const live = props.shipments.filter(
        (shipment) =>
            shipment.status.toLowerCase() !== 'cancelled' &&
            !shipment.is_superseded,
    );

    return (
        !['cancelled', 'archived', 'completed'].includes(props.order.status) &&
        props.order.shipping_status !== 'delivered' &&
        (['paid', 'partially_refunded'].includes(props.order.payment_status) ||
            Boolean(props.isCod)) &&
        live.length > 0 &&
        live.some(
            (shipment) => shipment.status.toLowerCase() !== 'delivered',
        ) &&
        live.every(
            (shipment) =>
                shipment.status.toLowerCase() !== 'returned' &&
                shipment.status.toLowerCase() !== 'delivery_failed' &&
                !shipment.awaiting_pickup &&
                Boolean(shipment.awb || shipment.tracking_number),
        )
    );
});

function missingResi(shipment: Shipment): string {
    return shipment.status.toLowerCase() === 'cancelled'
        ? '-'
        : 'Label menunggu';
}

function trackShipment(shipment: Shipment): void {
    trackingShipmentId.value = shipment.id;
    trackingError.value = null;
    router.post(
        `/account/orders/${props.order.public_id}/shipments/${shipment.id}/track`,
        {},
        {
            preserveScroll: true,
            onError: (errors) => {
                trackingError.value = {
                    id: shipment.id,
                    message:
                        errors.tracking ??
                        'Pelacakan belum bisa diperbarui saat ini.',
                };
            },
            onFinish: () => {
                trackingShipmentId.value = null;
            },
        },
    );
}

function confirmReceived(): void {
    confirmingReceived.value = true;
    receivedError.value = null;
    router.post(
        `/account/orders/${props.order.public_id}/confirm-received`,
        {},
        {
            preserveScroll: true,
            onSuccess: () => {
                showReceivedForm.value = false;
            },
            onError: (errors) => {
                receivedError.value =
                    errors.received ??
                    'Konfirmasi penerimaan belum bisa diproses saat ini.';
            },
            onFinish: () => {
                confirmingReceived.value = false;
            },
        },
    );
}

function retryPayment(): void {
    retryingPayment.value = true;
    router.post(
        `/account/orders/${props.order.public_id}/retry-payment`,
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                retryingPayment.value = false;
            },
        },
    );
}

function syncPayment(silent = false): void {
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
            // An automatic check keeps the page (open forms, polling) as it is.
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

usePaymentStatusPolling(
    () => syncPayment(true),
    () => pendingPayment.value !== null && canCheckStatus.value,
    () => paymentDeadline.value,
);

function cancelOrder(): void {
    cancellingOrder.value = true;
    cancelError.value = null;
    router.post(
        `/account/orders/${props.order.public_id}/cancel`,
        { reason: cancelReason.value || null },
        {
            preserveScroll: true,
            onSuccess: () => {
                showCancelForm.value = false;
            },
            onError: (errors) => {
                cancelError.value =
                    errors.cancel ?? 'Gagal membatalkan pesanan.';
            },
            onFinish: () => {
                cancellingOrder.value = false;
            },
        },
    );
}

function submitPaymentProof(): void {
    if (!proofFile.value) {
        proofError.value = 'Pilih file bukti transfer terlebih dahulu.';

        return;
    }

    uploadingProof.value = true;
    proofError.value = null;
    proofAmountError.value = null;
    router.post(
        `/account/orders/${props.order.public_id}/payment-proof`,
        {
            proof: proofFile.value,
            sender_name: proofSenderName.value || null,
            sender_bank: proofSenderBank.value || null,
            transfer_amount: proofAmount.value || null,
        },
        {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                proofFile.value = null;
            },
            onError: (errors) => {
                proofAmountError.value = errors.transfer_amount ?? null;
                proofError.value =
                    errors.proof ??
                    (errors.transfer_amount
                        ? null
                        : 'Gagal mengunggah bukti transfer.');
            },
            onFinish: () => {
                uploadingProof.value = false;
            },
        },
    );
}

function submitReturn(): void {
    const items = returnableItems.value
        .map((item) => ({
            order_item_id: item.id,
            qty: Number(returnQuantityOf(item)),
        }))
        .filter((row) => row.qty > 0);

    if (!items.length) {
        returnError.value = 'Pilih minimal satu item untuk diretur.';

        return;
    }

    returnSubmitting.value = true;
    returnError.value = null;
    router.post(
        `/account/orders/${props.order.public_id}/returns`,
        {
            reason: returnReason.value,
            description: returnDescription.value || null,
            items,
            evidence: returnEvidence.value,
        },
        {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                showReturnForm.value = false;
                returnEvidence.value = [];
                returnDescription.value = '';
                // The page now carries what is left after this return.
                typedQuantities.value = {};
            },
            onError: (errors) => {
                returnError.value =
                    errors.return ??
                    Object.values(errors)[0] ??
                    'Gagal mengajukan retur.';
            },
            onFinish: () => {
                returnSubmitting.value = false;
            },
        },
    );
}
</script>

<template>
    <Head :title="`Pesanan ${order.number}`" />

    <div class="flex flex-col gap-6 lg:gap-8">
        <header class="flex items-start justify-between gap-3">
            <div class="min-w-0">
                <h2
                    class="text-base font-semibold text-foreground tabular-nums"
                >
                    {{ order.number }}
                </h2>
                <p class="mt-1 text-sm text-muted-foreground">
                    Dipesan {{ formatDate(order.created_at) }}
                </p>
            </div>
            <OrderStatusBadge :order="statusOrder" class="mt-0.5" />
        </header>

        <div class="flex flex-col gap-3 empty:hidden">
            <Alert v-if="(refundDue ?? 0) > 0">
                <AlertDescription>
                    Pesanan ini dibatalkan setelah dibayar. Kami akan
                    mengembalikan
                    {{ formatMoney(refundDue!, order.currency_code) }} dan
                    mengabarimu begitu pengembaliannya kami catat.
                </AlertDescription>
            </Alert>

            <Alert v-if="unusablePayments?.length">
                <AlertDescription>
                    Kami menerima
                    {{
                        unusablePayments
                            .map((paid) =>
                                formatMoney(paid.amount, paid.currency),
                            )
                            .join(' dan ')
                    }}
                    yang tidak bisa dipakai untuk pesanan ini. Tim kami sedang
                    meninjaunya dan akan menghubungimu soal pengembalian
                    dananya.
                </AlertDescription>
            </Alert>

            <Alert v-if="openChargeUntil" variant="destructive">
                <AlertDescription>
                    Pesanan ini sudah dibatalkan. Jangan membayar VA atau QR
                    lamanya: kodenya masih bisa menerima uang sampai
                    {{ formatNotificationDateTime(openChargeUntil) }}.
                </AlertDescription>
            </Alert>

            <Alert v-if="flashError && !paymentError" variant="destructive">
                <AlertDescription>{{ flashError }}</AlertDescription>
            </Alert>

            <Alert
                v-if="paymentError && !(pendingPayment || canRetryPayment)"
                variant="destructive"
            >
                <AlertDescription>{{ paymentError }}</AlertDescription>
            </Alert>

            <Alert
                v-if="flashSuccess && !(pendingPayment || canRetryPayment)"
                variant="success"
            >
                <AlertDescription>{{ flashSuccess }}</AlertDescription>
            </Alert>
        </div>

        <div
            v-if="pendingPayment || canRetryPayment"
            class="flex flex-col gap-3"
        >
            <Alert v-if="paymentError" variant="destructive">
                <AlertDescription>{{ paymentError }}</AlertDescription>
            </Alert>
            <Alert v-else-if="flashInfo" variant="info">
                <AlertDescription>{{ flashInfo }}</AlertDescription>
            </Alert>
            <Alert v-else-if="flashSuccess" variant="success">
                <AlertDescription>{{ flashSuccess }}</AlertDescription>
            </Alert>

            <PaymentActionPanel
                v-if="pendingPayment"
                :action="pendingPayment"
                :expired-message="
                    expiredPaymentMessage(Boolean(canRetryPayment))
                "
            />
            <Card v-else>
                <CardHeader>
                    <CardTitle>Instruksi pembayaran belum siap</CardTitle>
                </CardHeader>
                <CardContent>
                    <p class="text-sm text-muted-foreground">
                        Pilih Bayar sekarang untuk membuatnya.
                    </p>
                </CardContent>
            </Card>

            <div class="flex flex-col gap-3 sm:flex-row">
                <Button
                    v-if="canCheckStatus"
                    type="button"
                    size="xl"
                    :variant="
                        canRetryPayment && paymentNeedsRenewal
                            ? 'outline'
                            : 'default'
                    "
                    class="w-full sm:w-auto sm:flex-1"
                    :disabled="checkingPayment"
                    @click="syncPayment()"
                >
                    {{
                        checkingPayment
                            ? 'Mengecek…'
                            : 'Sudah bayar? Cek status'
                    }}
                </Button>
                <Button
                    v-if="canRetryPayment && paymentNeedsRenewal"
                    type="button"
                    size="xl"
                    class="w-full sm:w-auto sm:flex-1"
                    :disabled="retryingPayment"
                    @click="retryPayment"
                >
                    {{
                        retryingPayment
                            ? 'Memproses…'
                            : pendingPayment
                              ? 'Buat ulang pembayaran'
                              : 'Bayar sekarang'
                    }}
                </Button>
            </div>
        </div>

        <Card v-else-if="offlinePayment">
            <CardHeader>
                <CardTitle>Informasi pembayaran</CardTitle>
                <CardDescription v-if="offlinePaymentTitle">
                    {{ offlinePaymentTitle }}
                </CardDescription>
            </CardHeader>
            <CardContent>
                <PaymentActionPanel :action="offlinePayment" />
            </CardContent>
        </Card>

        <div class="flex flex-col gap-3 empty:hidden">
            <div
                v-if="canConfirmReceived || canCancel || canRequestReturn"
                class="flex flex-col gap-3 sm:flex-row sm:flex-wrap"
            >
                <Button
                    v-if="canConfirmReceived"
                    type="button"
                    size="xl"
                    @click="showReceivedForm = !showReceivedForm"
                >
                    Tandai sudah diterima
                </Button>
                <Button
                    v-if="canCancel"
                    type="button"
                    variant="outline"
                    size="xl"
                    @click="showCancelForm = !showCancelForm"
                >
                    Batalkan pesanan
                </Button>
                <Button
                    v-if="canRequestReturn"
                    type="button"
                    variant="outline"
                    size="xl"
                    @click="showReturnForm = !showReturnForm"
                >
                    Ajukan retur
                </Button>
            </div>

            <Alert
                v-if="
                    order.shipping_status === 'delivered' &&
                    order.status !== 'completed'
                "
                variant="info"
            >
                <AlertDescription>
                    Paket sudah diterima. Menunggu toko mengonfirmasi
                    penyelesaian pembayaran.
                </AlertDescription>
            </Alert>

            <Card v-if="showReceivedForm && canConfirmReceived">
                <CardContent class="flex flex-col gap-3">
                    <p class="text-sm font-medium text-foreground">
                        Pesanan sudah diterima?
                    </p>
                    <p class="text-sm text-muted-foreground">
                        Pastikan paket sudah sampai dan isinya sesuai pesanan.
                        Konfirmasi ini tidak bisa dibatalkan.
                    </p>
                    <div class="flex gap-2">
                        <Button
                            type="button"
                            :disabled="confirmingReceived"
                            @click="confirmReceived"
                        >
                            {{
                                confirmingReceived
                                    ? 'Memproses…'
                                    : 'Ya, sudah diterima'
                            }}
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            @click="showReceivedForm = false"
                        >
                            Tutup
                        </Button>
                    </div>
                </CardContent>
            </Card>
            <p v-if="receivedError" class="text-sm text-destructive">
                {{ receivedError }}
            </p>

            <Card v-if="showCancelForm && canCancel">
                <CardContent class="flex flex-col gap-3">
                    <p class="text-sm font-medium text-foreground">
                        Batalkan pesanan ini?
                    </p>
                    <p
                        v-if="
                            paymentAction?.kind === 'instructions' ||
                            paymentAction?.kind === 'qr'
                        "
                        class="text-sm text-muted-foreground"
                    >
                        Setelah dibatalkan, jangan bayar lagi VA atau QR pesanan
                        ini.
                    </p>
                    <div class="flex flex-col gap-2">
                        <Label for="cancel_reason">Alasan (opsional)</Label>
                        <Input
                            id="cancel_reason"
                            v-model="cancelReason"
                            type="text"
                            class="h-11"
                        />
                    </div>
                    <p v-if="cancelError" class="text-sm text-destructive">
                        {{ cancelError }}
                    </p>
                    <div class="flex gap-2">
                        <Button
                            type="button"
                            variant="destructive"
                            :disabled="cancellingOrder"
                            @click="cancelOrder"
                        >
                            {{
                                cancellingOrder
                                    ? 'Membatalkan…'
                                    : 'Ya, batalkan pesanan'
                            }}
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            @click="showCancelForm = false"
                        >
                            Tutup
                        </Button>
                    </div>
                </CardContent>
            </Card>
        </div>

        <Card v-if="canUploadPaymentProof || (paymentProofs?.length ?? 0) > 0">
            <CardHeader>
                <CardTitle>Bukti transfer</CardTitle>
            </CardHeader>
            <CardContent class="flex flex-col gap-4">
                <ul
                    v-if="paymentProofs?.length"
                    class="flex flex-col divide-y divide-border"
                >
                    <li
                        v-for="proof in paymentProofs"
                        :key="proof.id"
                        class="flex flex-col gap-1 py-3 text-sm first:pt-0 last:pb-0"
                    >
                        <div class="flex items-start justify-between gap-3">
                            <p class="min-w-0 truncate text-foreground">
                                {{ proof.original_name }}
                            </p>
                            <span class="shrink-0 text-muted-foreground">
                                {{
                                    PROOF_STATUS_LABELS[proof.status] ??
                                    proof.status
                                }}
                            </span>
                        </div>
                        <p
                            v-if="proof.verification_notes"
                            class="text-muted-foreground"
                        >
                            {{ proof.verification_notes }}
                        </p>
                        <a
                            :href="proof.file_url"
                            target="_blank"
                            class="om-action-primary w-fit hover:underline"
                            >Lihat bukti</a
                        >
                    </li>
                </ul>
                <form
                    v-if="canUploadPaymentProof"
                    :class="
                        cn(
                            'grid gap-3 sm:grid-cols-2',
                            paymentProofs?.length &&
                                'border-t border-border pt-4',
                        )
                    "
                    @submit.prevent="submitPaymentProof"
                >
                    <div class="flex min-w-0 flex-col gap-2">
                        <Label for="proof_sender_bank">Bank pengirim</Label>
                        <Input
                            id="proof_sender_bank"
                            v-model="proofSenderBank"
                            type="text"
                            placeholder="BCA"
                            class="h-11"
                        />
                    </div>
                    <div class="flex min-w-0 flex-col gap-2">
                        <Label for="proof_sender_name">
                            Nama pemilik rekening
                        </Label>
                        <Input
                            id="proof_sender_name"
                            v-model="proofSenderName"
                            type="text"
                            class="h-11"
                        />
                    </div>
                    <div class="flex min-w-0 flex-col gap-2">
                        <Label for="proof_amount">Nominal transfer</Label>
                        <Input
                            id="proof_amount"
                            v-model.number="proofAmount"
                            type="number"
                            class="h-11 tabular-nums"
                            :aria-invalid="proofAmountError ? true : undefined"
                        />
                        <p
                            v-if="proofAmountError"
                            class="text-sm text-destructive"
                        >
                            {{ proofAmountError }}
                        </p>
                    </div>
                    <div class="flex min-w-0 flex-col gap-2">
                        <Label for="proof_file">File bukti transfer</Label>
                        <input
                            id="proof_file"
                            type="file"
                            accept=".jpg,.jpeg,.png,.webp,.pdf"
                            class="min-w-0 py-2 text-sm file:mr-3 file:h-9 file:rounded-md file:border file:border-input file:bg-background file:px-3 file:text-sm file:font-medium file:text-foreground"
                            @change="
                                (e) =>
                                    (proofFile =
                                        (e.target as HTMLInputElement)
                                            .files?.[0] ?? null)
                            "
                        />
                    </div>
                    <p
                        v-if="proofError"
                        class="text-sm text-destructive sm:col-span-2"
                    >
                        {{ proofError }}
                    </p>
                    <div class="sm:col-span-2">
                        <Button type="submit" :disabled="uploadingProof">
                            {{
                                uploadingProof
                                    ? 'Mengunggah…'
                                    : 'Unggah bukti transfer'
                            }}
                        </Button>
                    </div>
                </form>
            </CardContent>
        </Card>

        <Card v-if="showReturnForm || (returnRequests?.length ?? 0) > 0">
            <CardHeader>
                <CardTitle>Retur</CardTitle>
            </CardHeader>
            <CardContent class="flex flex-col gap-4">
                <ul
                    v-if="returnRequests?.length"
                    class="flex flex-col divide-y divide-border"
                >
                    <li
                        v-for="ret in returnRequests"
                        :key="ret.id"
                        class="flex flex-col gap-1 py-3 text-sm first:pt-0 last:pb-0"
                    >
                        <div class="flex items-start justify-between gap-3">
                            <p class="min-w-0 text-foreground">
                                Retur #{{ ret.id }}
                                <span class="text-muted-foreground">
                                    · {{ ret.reason }}
                                </span>
                            </p>
                            <span class="shrink-0 text-muted-foreground">
                                {{
                                    RETURN_STATUS_LABELS[ret.status] ??
                                    ret.status
                                }}
                            </span>
                        </div>
                        <p
                            v-if="returnedLines(ret)"
                            class="text-muted-foreground"
                        >
                            {{ returnedLines(ret) }}
                        </p>
                        <p
                            v-if="ret.resolution_notes"
                            class="text-muted-foreground"
                        >
                            {{ ret.resolution_notes }}
                        </p>
                        <ul
                            v-if="ret.evidence_urls.length"
                            class="flex flex-wrap gap-3"
                        >
                            <li
                                v-for="(url, index) in ret.evidence_urls"
                                :key="url"
                            >
                                <a
                                    :href="url"
                                    target="_blank"
                                    rel="noopener"
                                    class="om-action-primary hover:underline"
                                    >Bukti retur {{ index + 1 }}</a
                                >
                            </li>
                        </ul>
                    </li>
                </ul>
                <div
                    v-if="showReturnForm && canRequestReturn"
                    :class="
                        cn(
                            'flex flex-col gap-3',
                            returnRequests?.length &&
                                'border-t border-border pt-4',
                        )
                    "
                >
                    <div class="flex flex-col gap-2">
                        <Label for="return_reason">Alasan retur</Label>
                        <Input
                            id="return_reason"
                            v-model="returnReason"
                            type="text"
                            class="h-11"
                        />
                    </div>
                    <div class="flex flex-col gap-2">
                        <Label for="return_description">Kondisi barang</Label>
                        <textarea
                            id="return_description"
                            v-model="returnDescription"
                            rows="2"
                            class="w-full rounded-md border border-input bg-background px-3 py-2 text-sm outline-none focus-visible:border-ring focus-visible:ring-2 focus-visible:ring-ring/20"
                        />
                    </div>
                    <label
                        v-for="item in returnableItems"
                        :key="item.id"
                        class="flex items-center justify-between gap-3 text-sm"
                    >
                        <span class="min-w-0 truncate text-foreground">
                            {{ item.name }}
                            <span class="text-muted-foreground">
                                (maks {{ returnableOf(item) }})
                            </span>
                        </span>
                        <Input
                            :model-value="returnQuantityOf(item)"
                            @update:model-value="
                                typedQuantities[item.id] = $event
                            "
                            type="number"
                            min="0"
                            :max="returnableOf(item)"
                            class="w-20 shrink-0 text-right tabular-nums"
                        />
                    </label>
                    <div class="flex flex-col gap-2">
                        <Label for="return_evidence">
                            Bukti retur (opsional)
                        </Label>
                        <input
                            id="return_evidence"
                            type="file"
                            accept=".jpg,.jpeg,.png,.webp,.pdf"
                            multiple
                            aria-describedby="return_evidence_limit"
                            class="min-w-0 text-sm file:mr-3 file:h-9 file:rounded-md file:border file:border-input file:bg-background file:px-3 file:text-sm file:font-medium file:text-foreground"
                            @change="
                                (event) =>
                                    (returnEvidence = Array.from(
                                        (event.target as HTMLInputElement)
                                            .files ?? [],
                                    ))
                            "
                        />
                        <p
                            id="return_evidence_limit"
                            class="text-xs text-muted-foreground"
                        >
                            Maksimal 5 berkas, 5 MB per berkas.
                        </p>
                    </div>
                    <p v-if="returnError" class="text-sm text-destructive">
                        {{ returnError }}
                    </p>
                    <div>
                        <Button
                            type="button"
                            :disabled="returnSubmitting"
                            @click="submitReturn"
                        >
                            {{
                                returnSubmitting
                                    ? 'Mengirim…'
                                    : 'Kirim pengajuan retur'
                            }}
                        </Button>
                    </div>
                </div>
            </CardContent>
        </Card>

        <Card>
            <CardHeader>
                <CardTitle>Produk</CardTitle>
            </CardHeader>
            <CardContent>
                <ul class="flex flex-col divide-y divide-border">
                    <li
                        v-for="item in order.items"
                        :key="item.id"
                        class="flex flex-wrap gap-3 py-3 first:pt-0 last:pb-0"
                    >
                        <div
                            class="size-16 shrink-0 overflow-hidden rounded-md bg-muted"
                        >
                            <img
                                v-if="thumbnail(item)"
                                :src="thumbnail(item)!"
                                :alt="item.name"
                                loading="lazy"
                                class="size-full object-cover object-center"
                            />
                        </div>
                        <div class="min-w-0 grow basis-24">
                            <Link
                                v-if="itemProductSlug(item)"
                                :href="
                                    shop.product.url({
                                        product: itemProductSlug(item)!,
                                    })
                                "
                                class="line-clamp-2 text-sm font-medium text-foreground hover:underline"
                            >
                                {{ item.name }}
                            </Link>
                            <p
                                v-else
                                class="line-clamp-2 text-sm font-medium text-foreground"
                            >
                                {{ item.name }}
                            </p>
                            <p
                                v-if="item.sku"
                                class="mt-1 text-xs text-muted-foreground"
                            >
                                SKU {{ item.sku }}
                            </p>
                            <p
                                class="mt-1 text-sm text-muted-foreground tabular-nums"
                            >
                                {{ item.quantity }} ×
                                {{
                                    formatMoney(
                                        item.unit_price_amount,
                                        order.currency_code,
                                    )
                                }}
                            </p>
                        </div>
                        <p
                            class="shrink-0 text-sm text-foreground tabular-nums"
                        >
                            {{
                                formatMoney(
                                    item.unit_price_amount * item.quantity,
                                    order.currency_code,
                                )
                            }}
                        </p>
                        <!-- Full width under the item, in line with its name: a long component name gets room. -->
                        <div
                            v-if="item.bundle_items?.length"
                            class="basis-full pl-19 text-xs text-muted-foreground"
                        >
                            <p class="text-foreground">Isi per paket</p>
                            <BundleItems
                                :items="item.bundle_items"
                                class="mt-1"
                            />
                        </div>
                    </li>
                </ul>
            </CardContent>
        </Card>

        <div class="grid grid-cols-1 gap-6 lg:grid-cols-3 lg:gap-8">
            <Card v-if="order.shipping_address">
                <CardHeader>
                    <CardTitle>Alamat pengiriman</CardTitle>
                </CardHeader>
                <CardContent>
                    <address class="text-sm text-muted-foreground not-italic">
                        <p class="font-medium text-foreground">
                            {{
                                order.shipping_address.full_name ??
                                `${order.shipping_address.first_name ?? ''} ${order.shipping_address.last_name ?? ''}`.trim()
                            }}
                        </p>
                        <p class="mt-1">
                            {{ order.shipping_address.street_address }}
                        </p>
                        <p v-if="order.shipping_address.street_address_plus">
                            {{ order.shipping_address.street_address_plus }}
                        </p>
                        <p>
                            {{ order.shipping_address.city }}
                            {{ order.shipping_address.postal_code }}
                        </p>
                        <p
                            v-if="
                                order.shipping_address.country?.name ||
                                order.shipping_address.country_name
                            "
                        >
                            {{
                                order.shipping_address.country?.name ??
                                order.shipping_address.country_name
                            }}
                        </p>
                    </address>
                </CardContent>
            </Card>

            <Card class="lg:col-span-2">
                <CardHeader
                    class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1"
                >
                    <CardTitle>Ringkasan pesanan</CardTitle>
                    <a
                        :href="`/account/orders/${order.public_id}/invoice?download=1`"
                        download
                        class="om-action-primary hover:underline"
                    >
                        Cetak invoice
                    </a>
                </CardHeader>
                <CardContent>
                    <dl
                        class="flex flex-col gap-2 text-sm tabular-nums [&_dd]:ml-auto [&_dt]:grow [&_dt]:basis-[min-content]"
                    >
                        <div class="flex flex-wrap justify-between gap-x-3">
                            <dt class="text-muted-foreground">Produk</dt>
                            <dd class="text-foreground">
                                {{
                                    formatMoney(itemsTotal, order.currency_code)
                                }}
                            </dd>
                        </div>
                        <div class="flex flex-wrap justify-between gap-x-3">
                            <dt class="text-muted-foreground">
                                Ongkir
                                <span
                                    v-if="order.shipping_option?.carrier?.name"
                                    >({{
                                        order.shipping_option.carrier.name
                                    }})</span
                                >
                            </dt>
                            <dd class="text-foreground">
                                {{
                                    shippingPrice > 0
                                        ? formatMoney(
                                              shippingPrice,
                                              order.currency_code,
                                          )
                                        : 'Gratis'
                                }}
                            </dd>
                        </div>
                        <div
                            v-if="(summary?.discount ?? 0) > 0"
                            class="flex flex-wrap justify-between gap-x-3"
                        >
                            <dt class="text-muted-foreground">Diskon kupon</dt>
                            <dd class="text-om-sale-text">
                                −{{
                                    formatMoney(
                                        summary!.discount,
                                        order.currency_code,
                                    )
                                }}
                            </dd>
                        </div>
                        <div
                            v-if="(order.tax_amount ?? 0) > 0"
                            class="flex flex-wrap justify-between gap-x-3"
                        >
                            <dt class="text-muted-foreground">
                                {{
                                    summary?.tax_inclusive
                                        ? 'Pajak (termasuk PPN)'
                                        : 'Pajak'
                                }}
                            </dt>
                            <dd class="text-foreground">
                                {{
                                    formatMoney(
                                        order.tax_amount!,
                                        order.currency_code,
                                    )
                                }}
                            </dd>
                        </div>
                        <div
                            class="mt-1 flex flex-wrap justify-between gap-x-3 border-t border-border pt-3"
                        >
                            <dt class="font-medium text-foreground">Total</dt>
                            <dd class="font-semibold text-foreground">
                                {{
                                    formatMoney(
                                        order.price_amount,
                                        order.currency_code,
                                    )
                                }}
                            </dd>
                        </div>
                        <!-- Money sent back comes after what was paid: the lines above add up to the total. -->
                        <template v-if="(refundedTotal ?? 0) > 0">
                            <div class="flex flex-wrap justify-between gap-x-3">
                                <dt class="text-muted-foreground">
                                    Sudah dikembalikan
                                </dt>
                                <dd class="text-foreground">
                                    −{{
                                        formatMoney(
                                            refundedTotal!,
                                            order.currency_code,
                                        )
                                    }}
                                </dd>
                            </div>
                            <div
                                v-if="paidAfterRefund !== null"
                                class="flex flex-wrap justify-between gap-x-3"
                            >
                                <dt class="text-muted-foreground">
                                    Dibayar setelah dikembalikan
                                </dt>
                                <dd class="text-foreground">
                                    {{
                                        formatMoney(
                                            paidAfterRefund,
                                            order.currency_code,
                                        )
                                    }}
                                </dd>
                            </div>
                        </template>
                    </dl>
                </CardContent>
            </Card>
        </div>

        <Card v-if="shipments.length">
            <CardHeader>
                <CardTitle>Pengiriman</CardTitle>
            </CardHeader>
            <CardContent>
                <ul class="flex flex-col divide-y divide-border">
                    <li
                        v-for="(shipment, index) in shipments"
                        :key="shipment.id"
                        class="flex flex-col gap-3 py-4 first:pt-0 last:pb-0"
                    >
                        <div class="flex items-start justify-between gap-3">
                            <div class="min-w-0">
                                <p class="text-sm font-medium text-foreground">
                                    Paket {{ index + 1 }}
                                    <span v-if="shipment.inventory_name">
                                        · {{ shipment.inventory_name }}
                                    </span>
                                </p>
                                <div class="mt-1 flex items-center gap-2">
                                    <img
                                        v-if="shipment.carrier_logo"
                                        :src="shipment.carrier_logo"
                                        :alt="shipment.carrier ?? undefined"
                                        class="h-4 w-auto object-contain"
                                    />
                                    <p class="text-sm text-muted-foreground">
                                        {{
                                            shipmentCourier(shipment) ||
                                            'Kurir menunggu'
                                        }}
                                    </p>
                                </div>
                            </div>
                            <p
                                class="shrink-0 text-right text-sm text-foreground"
                            >
                                {{ formatShipmentStatus(shipment.status) }}
                                <span
                                    v-if="shipment.is_superseded"
                                    class="block text-xs text-muted-foreground"
                                >
                                    Dikirim ulang
                                </span>
                            </p>
                        </div>

                        <dl
                            class="flex flex-col gap-2 text-sm [&_dd]:ml-auto [&_dt]:grow [&_dt]:basis-[min-content]"
                        >
                            <div class="flex flex-wrap justify-between gap-x-3">
                                <dt class="text-muted-foreground">
                                    Nomor resi
                                </dt>
                                <dd
                                    class="min-w-0 text-right break-all text-foreground tabular-nums"
                                >
                                    {{
                                        shipment.tracking_number ??
                                        shipment.awb ??
                                        missingResi(shipment)
                                    }}
                                </dd>
                            </div>
                            <div
                                v-if="
                                    shipment.awb &&
                                    shipment.tracking_number &&
                                    shipment.awb !== shipment.tracking_number
                                "
                                class="flex flex-wrap justify-between gap-x-3"
                            >
                                <dt class="text-muted-foreground">AWB</dt>
                                <dd
                                    class="min-w-0 text-right break-all text-foreground tabular-nums"
                                >
                                    {{ shipment.awb }}
                                </dd>
                            </div>
                            <div
                                v-if="parcelsAddUp"
                                class="flex flex-wrap justify-between gap-x-3"
                            >
                                <dt class="text-muted-foreground">
                                    Biaya ongkir
                                </dt>
                                <dd class="text-foreground tabular-nums">
                                    {{
                                        formatMoney(
                                            shipment.cost,
                                            shipment.currency,
                                        )
                                    }}
                                </dd>
                            </div>
                        </dl>

                        <div
                            v-if="
                                ((shipment.awb || shipment.tracking_number) &&
                                    shipment.can_track !== false) ||
                                shipment.tracking_history.length
                            "
                            class="flex flex-col gap-3"
                        >
                            <Button
                                v-if="
                                    (shipment.awb ||
                                        shipment.tracking_number) &&
                                    shipment.can_track !== false
                                "
                                type="button"
                                :disabled="trackingShipmentId === shipment.id"
                                variant="outline"
                                class="w-fit"
                                @click="trackShipment(shipment)"
                            >
                                {{
                                    trackingShipmentId === shipment.id
                                        ? 'Melacak…'
                                        : 'Lacak paket'
                                }}
                            </Button>

                            <p
                                v-if="trackingError?.id === shipment.id"
                                class="text-sm text-destructive"
                            >
                                {{ trackingError.message }}
                            </p>

                            <ol
                                v-if="shipment.tracking_history.length"
                                class="flex flex-col gap-3 border-l border-border pl-4"
                            >
                                <li
                                    v-for="(
                                        event, eventIndex
                                    ) in shipment.tracking_history"
                                    :key="eventIndex"
                                    class="relative"
                                >
                                    <span
                                        class="absolute top-1.5 -left-[21px] size-2 rounded-full bg-muted-foreground/50"
                                    />
                                    <p class="text-sm text-foreground">
                                        {{ event.description }}
                                    </p>
                                    <p
                                        v-if="event.datetime || event.location"
                                        class="mt-1 text-xs text-muted-foreground"
                                    >
                                        <span v-if="event.datetime">{{
                                            formatNotificationDateTime(
                                                event.datetime,
                                            ) || event.datetime
                                        }}</span>
                                        <span
                                            v-if="
                                                event.datetime && event.location
                                            "
                                        >
                                            ·
                                        </span>
                                        <span v-if="event.location">{{
                                            event.location
                                        }}</span>
                                    </p>
                                </li>
                            </ol>
                        </div>
                    </li>
                </ul>
            </CardContent>
        </Card>
    </div>
</template>
