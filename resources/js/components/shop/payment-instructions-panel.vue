<script setup lang="ts">
import {
    Check,
    ChevronDown,
    Clock3,
    Copy,
    Download,
    ExternalLink,
} from 'lucide-vue-next';
import QRCode from 'qrcode';
import { computed, onMounted, ref, watch } from 'vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { usePaymentCountdown } from '@/composables/usePaymentDeadline';
import { formatMoney } from '@/lib/format';
import {
    expiredPaymentMessage,
    formatPaymentDeadline,
    parsePaymentDeadline,
} from '@/lib/payment-deadline';
import { guideFor, qrisGuide } from '@/lib/payment-guides';
import type { PaymentGuide } from '@/lib/payment-guides';
import { qrisFileName, qrisMerchantName } from '@/lib/qris';

// Neutral instructions payload of paymentAction kind 'instructions' / 'qr'
// (shape documented on App\Payment\Contracts\ProvidesPaymentAction).
export type PaymentInstructions = {
    payment_id: string;
    payment_type: 'bank_transfer' | 'qris' | string;
    virtual_account_number?: string | null;
    bank_code?: string | null;
    qris_string?: string | null;
    payment_url?: string | null;
    expiry_date?: string | null;
    amount: number;
    currency_code: string;
};

const props = withDefaults(
    defineProps<{
        payment: PaymentInstructions;
        /** Shown in place of the VA / QR once the deadline has passed. */
        expiredMessage?: string;
    }>(),
    {
        expiredMessage: () => expiredPaymentMessage(true),
    },
);

type CopyKey = 'va' | 'amount' | 'qris';

const copiedKey = ref<CopyKey | null>(null);
const qrDataUrl = ref<string | null>(null);
const qrError = ref(false);

const isVa = computed(() => props.payment.payment_type === 'bank_transfer');
const isQris = computed(() => props.payment.payment_type === 'qris');
const merchantName = computed(() =>
    qrisMerchantName(props.payment.qris_string),
);

const methodLabel = computed(() => {
    if (isVa.value) {
        return `Transfer VA ${props.payment.bank_code ?? ''}`.trim();
    }

    if (isQris.value) {
        return 'QRIS';
    }

    return 'Pembayaran';
});

const deadline = computed(() =>
    parsePaymentDeadline(props.payment.expiry_date),
);
const countdown = usePaymentCountdown(() => deadline.value);
const expired = computed(() => countdown.value?.expired ?? false);

const formattedExpiry = computed(() => {
    if (deadline.value !== null) {
        return formatPaymentDeadline(deadline.value);
    }

    return props.payment.expiry_date ? String(props.payment.expiry_date) : null;
});

// The same steps as the app (mobile/lib/payment-guides.ts).
const guides = computed<PaymentGuide[]>(() => {
    if (isQris.value && props.payment.qris_string) {
        return [qrisGuide()];
    }

    if (isVa.value && props.payment.virtual_account_number) {
        return guideFor(
            props.payment.bank_code,
            props.payment.virtual_account_number,
        );
    }

    return [];
});

const openGuide = ref<string | null>(null);

watch(
    guides,
    (list) => {
        openGuide.value = list[0]?.title ?? null;
    },
    { immediate: true },
);

function toggleGuide(title: string): void {
    openGuide.value = openGuide.value === title ? null : title;
}

async function renderQr(value: string | null | undefined): Promise<void> {
    qrDataUrl.value = null;
    qrError.value = false;

    if (!value) {
        return;
    }

    try {
        // Twice the shown size: sharp on dense screens and in the saved PNG.
        qrDataUrl.value = await QRCode.toDataURL(value, {
            width: 440,
            margin: 2,
            errorCorrectionLevel: 'M',
        });
    } catch {
        qrError.value = true;
    }
}

function copy(text: string, key: CopyKey): void {
    navigator.clipboard.writeText(text).then(() => {
        copiedKey.value = key;
        setTimeout(() => {
            if (copiedKey.value === key) {
                copiedKey.value = null;
            }
        }, 2000);
    });
}

onMounted(() => {
    if (isQris.value) {
        void renderQr(props.payment.qris_string);
    }
});

watch(
    () => props.payment.qris_string,
    (value) => {
        if (isQris.value) {
            void renderQr(value);
        }
    },
);

// One size for every copy button, so the VA number and the amount line up.
const copyButtonClass = 'w-28 max-w-full';
</script>

<template>
    <section
        class="flex flex-col gap-5 rounded-lg border border-border bg-card p-5 text-card-foreground"
    >
        <div class="flex items-center justify-between gap-3">
            <p class="text-sm font-medium text-foreground">
                {{ methodLabel }}
            </p>
            <!-- While it can be paid, the page itself already says so. -->
            <Badge v-if="expired" variant="danger">Kedaluwarsa</Badge>
        </div>

        <Alert
            v-if="expired"
            variant="destructive"
            class="border-om-sale-text/20 bg-om-sale-soft text-om-sale-text"
        >
            <Clock3 aria-hidden="true" />
            <AlertDescription class="text-sm text-current">
                {{ expiredMessage }}
            </AlertDescription>
        </Alert>

        <template v-else-if="isVa && payment.virtual_account_number">
            <div class="flex flex-col gap-1">
                <div
                    class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1"
                >
                    <p class="text-xs text-muted-foreground">
                        Nomor Virtual Account
                    </p>
                    <Button
                        type="button"
                        variant="outline"
                        :class="copyButtonClass"
                        :aria-label="
                            copiedKey === 'va'
                                ? 'Nomor Virtual Account tersalin'
                                : 'Salin nomor Virtual Account'
                        "
                        @click="copy(payment.virtual_account_number!, 'va')"
                    >
                        <component
                            :is="copiedKey === 'va' ? Check : Copy"
                            aria-hidden="true"
                        />
                        {{ copiedKey === 'va' ? 'Tersalin' : 'Salin' }}
                    </Button>
                </div>
                <span
                    class="text-2xl font-semibold tracking-wide break-all text-foreground tabular-nums select-all"
                >
                    {{ payment.virtual_account_number }}
                </span>
            </div>

            <Button
                v-if="payment.payment_url"
                as-child
                variant="outline"
                class="w-full"
            >
                <a
                    :href="payment.payment_url"
                    target="_blank"
                    rel="noopener noreferrer"
                >
                    <ExternalLink aria-hidden="true" />
                    Buka halaman bayar
                </a>
            </Button>
        </template>

        <template v-else-if="isQris && payment.qris_string">
            <div class="flex flex-col items-center gap-3">
                <p
                    v-if="merchantName"
                    class="text-center text-sm font-medium text-foreground"
                >
                    {{ merchantName }}
                </p>

                <img
                    v-if="qrDataUrl"
                    :src="qrDataUrl"
                    :alt="
                        merchantName ? `Kode QRIS ${merchantName}` : 'Kode QRIS'
                    "
                    class="block size-[232px] rounded-lg border border-border bg-white p-3"
                    width="232"
                    height="232"
                />
                <p
                    v-else-if="qrError"
                    class="text-center text-sm text-destructive"
                >
                    QR gagal dimuat. Salin kode di bawah.
                </p>
                <p v-else class="text-sm text-muted-foreground">
                    Menyiapkan QR…
                </p>

                <p class="text-center text-xs text-muted-foreground">
                    Scan dari aplikasi m-banking atau e-wallet
                </p>

                <div class="grid w-full grid-cols-2 gap-3 sm:w-auto">
                    <Button v-if="qrDataUrl" as-child variant="outline">
                        <a
                            :href="qrDataUrl"
                            :download="qrisFileName(payment.payment_id)"
                        >
                            <Download aria-hidden="true" />
                            Simpan QRIS
                        </a>
                    </Button>
                    <Button
                        type="button"
                        variant="outline"
                        :class="!qrDataUrl && 'col-span-2'"
                        @click="copy(payment.qris_string!, 'qris')"
                    >
                        <component
                            :is="copiedKey === 'qris' ? Check : Copy"
                            aria-hidden="true"
                        />
                        {{
                            copiedKey === 'qris'
                                ? 'Kode tersalin'
                                : 'Salin kode QRIS'
                        }}
                    </Button>
                </div>
            </div>

            <Button
                v-if="payment.payment_url"
                as-child
                variant="outline"
                class="w-full"
            >
                <a
                    :href="payment.payment_url"
                    target="_blank"
                    rel="noopener noreferrer"
                >
                    <ExternalLink aria-hidden="true" />
                    Buka halaman bayar
                </a>
            </Button>
        </template>

        <div v-else-if="payment.payment_url" class="flex flex-col gap-3">
            <p class="text-sm text-foreground">
                Instruksi lengkap tersedia di halaman pembayaran
            </p>
            <Button as-child size="xl">
                <a
                    :href="payment.payment_url"
                    target="_blank"
                    rel="noopener noreferrer"
                >
                    Buka halaman bayar
                </a>
            </Button>
        </div>

        <Alert v-else variant="warning">
            <AlertDescription class="text-sm text-current">
                Instruksi pembayaran belum lengkap. Coba buat ulang dari halaman
                pesanan.
            </AlertDescription>
        </Alert>

        <div class="om-receipt-total flex flex-col gap-1">
            <div
                class="flex min-h-9 flex-wrap items-center justify-between gap-x-3 gap-y-1"
            >
                <p class="text-xs text-muted-foreground">Total pembayaran</p>
                <Button
                    v-if="isVa && !expired"
                    type="button"
                    variant="outline"
                    :class="copyButtonClass"
                    :aria-label="
                        copiedKey === 'amount'
                            ? 'Nominal tersalin'
                            : 'Salin nominal'
                    "
                    @click="copy(String(payment.amount), 'amount')"
                >
                    <component
                        :is="copiedKey === 'amount' ? Check : Copy"
                        aria-hidden="true"
                    />
                    {{ copiedKey === 'amount' ? 'Tersalin' : 'Salin' }}
                </Button>
            </div>
            <span class="text-2xl font-semibold text-om-navy tabular-nums">
                {{ formatMoney(payment.amount, payment.currency_code) }}
            </span>
            <div
                v-if="formattedExpiry && !expired"
                class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 text-xs"
                :class="
                    countdown?.urgent
                        ? 'text-om-sale-text'
                        : 'text-muted-foreground'
                "
            >
                <span>Bayar sebelum {{ formattedExpiry }}</span>
                <span
                    v-if="countdown"
                    role="timer"
                    :aria-label="`Sisa waktu pembayaran: ${countdown.spoken}`"
                    class="inline-flex items-center gap-1 font-medium tabular-nums"
                >
                    <Clock3 class="size-4" aria-hidden="true" />
                    {{ countdown.text }}
                </span>
            </div>
        </div>

        <div
            v-if="!expired && guides.length > 0"
            class="flex flex-col border-t border-border pt-4"
        >
            <h3 class="text-sm font-medium text-foreground">Cara bayar</h3>
            <ul class="divide-y divide-border">
                <li v-for="guide in guides" :key="guide.title">
                    <button
                        type="button"
                        class="flex min-h-11 w-full items-center justify-between gap-3 py-2 text-left text-sm text-foreground focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none"
                        :aria-expanded="openGuide === guide.title"
                        @click="toggleGuide(guide.title)"
                    >
                        {{ guide.title }}
                        <ChevronDown
                            class="size-4 shrink-0 text-muted-foreground"
                            :class="openGuide === guide.title && 'rotate-180'"
                            aria-hidden="true"
                        />
                    </button>
                    <ol
                        v-if="openGuide === guide.title"
                        class="flex flex-col gap-2 pb-4"
                    >
                        <li
                            v-for="(step, index) in guide.steps"
                            :key="index"
                            class="flex gap-2 text-sm"
                        >
                            <span
                                class="w-5 shrink-0 text-muted-foreground tabular-nums"
                                >{{ index + 1 }}.</span
                            >
                            <span
                                class="min-w-0 wrap-anywhere text-foreground"
                                >{{ step }}</span
                            >
                        </li>
                    </ol>
                </li>
            </ul>
        </div>

        <div
            class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 border-t border-border pt-4 text-xs text-muted-foreground"
        >
            <span
                >Status pesanan diperbarui otomatis setelah kamu membayar</span
            >
            <span class="tabular-nums">Referensi {{ payment.payment_id }}</span>
        </div>
    </section>
</template>
