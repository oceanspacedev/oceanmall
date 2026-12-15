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
        /** The page may already say "not paid yet" in its own header. */
        showStatusBadge?: boolean;
    }>(),
    {
        expiredMessage: () => expiredPaymentMessage(true),
        showStatusBadge: true,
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

const copyButtonClass =
    'inline-flex h-8 shrink-0 items-center gap-1.5 rounded-md bg-[var(--om-navy)]/[0.06] px-2.5 text-[12px] font-medium text-[var(--om-navy)] transition-colors duration-150 hover:bg-[var(--om-navy)]/[0.1] focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none';
</script>

<template>
    <section
        class="overflow-hidden rounded-xl border border-border bg-card text-card-foreground"
    >
        <div class="flex flex-col gap-4 p-5">
            <div class="flex items-center justify-between gap-3">
                <p class="text-[13px] font-medium text-muted-foreground">
                    {{ methodLabel }}
                </p>
                <Badge
                    v-if="showStatusBadge"
                    :variant="expired ? 'destructive' : 'warning'"
                    class="rounded-md text-[12px]"
                >
                    {{ expired ? 'Kedaluwarsa' : 'Menunggu pembayaran' }}
                </Badge>
            </div>

            <div class="flex items-end justify-between gap-3">
                <div class="flex min-w-0 flex-col gap-0.5">
                    <p class="text-[12px] text-muted-foreground">
                        Total pembayaran
                    </p>
                    <p
                        class="text-[24px] leading-tight font-semibold text-[var(--om-navy)] tabular-nums sm:text-[26px]"
                    >
                        {{ formatMoney(payment.amount, payment.currency_code) }}
                    </p>
                </div>
                <button
                    v-if="isVa && !expired"
                    type="button"
                    :class="copyButtonClass"
                    @click="copy(String(payment.amount), 'amount')"
                >
                    <component
                        :is="copiedKey === 'amount' ? Check : Copy"
                        class="size-3.5 stroke-[1.5]"
                        aria-hidden="true"
                    />
                    {{ copiedKey === 'amount' ? 'Tersalin' : 'Salin nominal' }}
                </button>
            </div>

            <div
                v-if="formattedExpiry && !expired"
                class="flex flex-wrap items-center justify-between gap-2 rounded-lg px-3 py-2 text-[12px]"
                :class="
                    countdown?.urgent
                        ? 'bg-[var(--om-sale-soft)] text-[var(--om-sale)]'
                        : 'bg-muted/70 text-muted-foreground'
                "
            >
                <span>
                    Batas bayar
                    <span
                        class="font-medium"
                        :class="countdown?.urgent ? '' : 'text-foreground'"
                        >{{ formattedExpiry }}</span
                    >
                </span>
                <span
                    v-if="countdown"
                    role="timer"
                    :aria-label="`Sisa waktu pembayaran: ${countdown.spoken}`"
                    class="inline-flex items-center gap-1.5 font-semibold tabular-nums"
                >
                    <Clock3 class="size-3.5 stroke-[1.5]" aria-hidden="true" />
                    {{ countdown.text }}
                </span>
            </div>
        </div>

        <div class="border-t border-dashed border-input" />

        <div class="flex flex-col gap-4 p-5">
            <Alert
                v-if="expired"
                variant="destructive"
                class="border-[var(--om-sale)]/20 bg-[var(--om-sale-soft)] py-2 text-[var(--om-sale)]"
            >
                <Clock3 class="size-4 stroke-[1.5]" aria-hidden="true" />
                <AlertDescription class="text-[12px] text-current">
                    {{ expiredMessage }}
                </AlertDescription>
            </Alert>

            <template v-else-if="isVa && payment.virtual_account_number">
                <div
                    class="flex flex-col gap-1.5 rounded-lg border border-border bg-muted/40 p-4"
                >
                    <div class="flex items-center justify-between gap-3">
                        <p class="text-[12px] text-muted-foreground">
                            Nomor Virtual Account
                        </p>
                        <button
                            type="button"
                            :class="copyButtonClass"
                            @click="copy(payment.virtual_account_number!, 'va')"
                        >
                            <component
                                :is="copiedKey === 'va' ? Check : Copy"
                                class="size-3.5 stroke-[1.5]"
                                aria-hidden="true"
                            />
                            {{
                                copiedKey === 'va' ? 'Tersalin' : 'Salin nomor'
                            }}
                        </button>
                    </div>
                    <span
                        class="block font-mono text-[20px] font-semibold tracking-wider break-all text-foreground tabular-nums select-all sm:text-[22px]"
                    >
                        {{ payment.virtual_account_number }}
                    </span>
                </div>

                <Button
                    v-if="payment.payment_url"
                    as-child
                    variant="outline"
                    class="h-10 w-full rounded-lg text-[13px] font-medium"
                >
                    <a
                        :href="payment.payment_url"
                        target="_blank"
                        rel="noopener noreferrer"
                    >
                        <ExternalLink
                            class="size-4 stroke-[1.5]"
                            aria-hidden="true"
                        />
                        Buka halaman bayar
                    </a>
                </Button>
            </template>

            <template v-else-if="isQris && payment.qris_string">
                <div
                    class="flex flex-col items-center gap-3 rounded-lg border border-border bg-muted/40 p-5"
                >
                    <p
                        v-if="merchantName"
                        class="text-center text-[14px] font-semibold text-foreground"
                    >
                        {{ merchantName }}
                    </p>

                    <div
                        v-if="qrDataUrl"
                        class="relative rounded-lg border border-border bg-white p-3"
                    >
                        <img
                            :src="qrDataUrl"
                            :alt="
                                merchantName
                                    ? `Kode QRIS ${merchantName}`
                                    : 'Kode QRIS'
                            "
                            class="block size-[208px]"
                            width="208"
                            height="208"
                        />
                        <span
                            class="pointer-events-none absolute top-1.5 left-1.5 size-2.5 rounded-tl-sm border-t-2 border-l-2 border-[var(--om-navy)]/35"
                            aria-hidden="true"
                        />
                        <span
                            class="pointer-events-none absolute top-1.5 right-1.5 size-2.5 rounded-tr-sm border-t-2 border-r-2 border-[var(--om-navy)]/35"
                            aria-hidden="true"
                        />
                        <span
                            class="pointer-events-none absolute bottom-1.5 left-1.5 size-2.5 rounded-bl-sm border-b-2 border-l-2 border-[var(--om-navy)]/35"
                            aria-hidden="true"
                        />
                        <span
                            class="pointer-events-none absolute right-1.5 bottom-1.5 size-2.5 rounded-br-sm border-r-2 border-b-2 border-[var(--om-navy)]/35"
                            aria-hidden="true"
                        />
                    </div>
                    <p
                        v-else-if="qrError"
                        class="text-center text-[12px] text-destructive"
                    >
                        QR gagal dimuat. Salin kode di bawah.
                    </p>
                    <p v-else class="text-[12px] text-muted-foreground">
                        Menyiapkan QR…
                    </p>

                    <p class="text-center text-[12px] text-muted-foreground">
                        Scan dari aplikasi m-banking atau e-wallet
                    </p>

                    <div
                        class="flex flex-wrap items-center justify-center gap-2"
                    >
                        <Button
                            v-if="qrDataUrl"
                            as-child
                            variant="outline"
                            class="h-9 rounded-lg text-[12px] font-medium"
                        >
                            <a
                                :href="qrDataUrl"
                                :download="qrisFileName(payment.payment_id)"
                            >
                                <Download
                                    class="size-4 stroke-[1.5]"
                                    aria-hidden="true"
                                />
                                Simpan QRIS
                            </a>
                        </Button>
                        <Button
                            type="button"
                            variant="ghost"
                            class="h-9 rounded-lg text-[12px] font-medium text-[var(--om-navy)] hover:text-[var(--om-navy)]"
                            @click="copy(payment.qris_string!, 'qris')"
                        >
                            <component
                                :is="copiedKey === 'qris' ? Check : Copy"
                                class="size-4 stroke-[1.5]"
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
                    class="h-10 w-full rounded-lg text-[13px] font-medium"
                >
                    <a
                        :href="payment.payment_url"
                        target="_blank"
                        rel="noopener noreferrer"
                    >
                        <ExternalLink
                            class="size-4 stroke-[1.5]"
                            aria-hidden="true"
                        />
                        Buka halaman bayar
                    </a>
                </Button>
            </template>

            <div
                v-else-if="payment.payment_url"
                class="flex flex-col gap-3 rounded-lg border border-border bg-muted/40 p-4"
            >
                <p class="text-[13px] text-foreground">
                    Instruksi lengkap tersedia di halaman pembayaran
                </p>
                <Button as-child size="xl" class="rounded-lg">
                    <a
                        :href="payment.payment_url"
                        target="_blank"
                        rel="noopener noreferrer"
                    >
                        Buka halaman bayar
                    </a>
                </Button>
            </div>

            <Alert v-else variant="warning" class="py-2">
                <AlertDescription class="text-[12px] text-current">
                    Instruksi pembayaran belum lengkap. Coba buat ulang dari
                    halaman pesanan.
                </AlertDescription>
            </Alert>

            <div
                v-if="!expired && guides.length > 0"
                class="flex flex-col gap-1 border-t border-dashed border-input pt-4"
            >
                <h3 class="text-[13px] font-semibold text-foreground">
                    Cara bayar
                </h3>
                <ul class="divide-y divide-border">
                    <li v-for="guide in guides" :key="guide.title">
                        <button
                            type="button"
                            class="flex w-full items-center justify-between gap-3 py-3 text-left text-[13px] font-medium text-foreground focus-visible:outline-none"
                            :aria-expanded="openGuide === guide.title"
                            @click="toggleGuide(guide.title)"
                        >
                            {{ guide.title }}
                            <ChevronDown
                                class="size-4 stroke-[1.5] text-muted-foreground transition-transform duration-150 ease-[cubic-bezier(0.22,1,0.36,1)]"
                                :class="
                                    openGuide === guide.title && 'rotate-180'
                                "
                                aria-hidden="true"
                            />
                        </button>
                        <ol
                            v-if="openGuide === guide.title"
                            class="flex flex-col gap-2 pb-3"
                        >
                            <li
                                v-for="(step, index) in guide.steps"
                                :key="index"
                                class="flex gap-2 text-[13px] leading-5"
                            >
                                <span
                                    class="w-5 shrink-0 text-[12px] leading-5 text-muted-foreground tabular-nums"
                                    >{{ index + 1 }}.</span
                                >
                                <span class="text-foreground">{{ step }}</span>
                            </li>
                        </ol>
                    </li>
                </ul>
            </div>

            <div
                class="flex flex-wrap items-center justify-between gap-2 border-t border-border pt-3 text-[12px] text-muted-foreground"
            >
                <span
                    >Status pesanan diperbarui otomatis setelah kamu
                    membayar</span
                >
                <span class="font-mono tabular-nums">
                    Ref {{ payment.payment_id }}
                </span>
            </div>
        </div>
    </section>
</template>
