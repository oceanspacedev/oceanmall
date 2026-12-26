<script setup lang="ts">
import { ShieldCheck } from 'lucide-vue-next';
import { ref } from 'vue';
import { Button } from '@/components/ui/button';
import { useStripeElements } from '@/composables/useStripeElements';
import { formatMoney } from '@/lib/format';

const props = defineProps<{
    clientSecret: string;
    publishableKey: string;
    returnUrl: string;
    total?: number;
    // The cart's currency: the total is the cart's money.
    currency: string;
    totalTaxLabel?: string;
}>();

const mount = ref<HTMLElement | null>(null);

const { submitting, error, confirm } = useStripeElements(
    {
        clientSecret: props.clientSecret,
        publishableKey: props.publishableKey,
    },
    () => mount.value,
);

async function pay(): Promise<void> {
    await confirm(props.returnUrl);
}
</script>

<template>
    <div class="flex flex-col gap-4">
        <div ref="mount" class="min-h-[240px]" />

        <p v-if="error" class="text-sm text-destructive">{{ error }}</p>

        <div class="om-receipt-total flex flex-col gap-3">
            <div
                class="flex flex-wrap items-center justify-between gap-x-4 gap-y-3"
            >
                <div v-if="total !== undefined" class="flex flex-col">
                    <span class="text-xs text-muted-foreground"
                        >Total {{ totalTaxLabel }}</span
                    >
                    <span
                        class="text-xl font-semibold text-om-navy tabular-nums"
                        >{{ formatMoney(total, currency) }}</span
                    >
                </div>
                <Button
                    type="button"
                    size="xl"
                    class="px-6"
                    :disabled="submitting"
                    @click="pay"
                >
                    {{ submitting ? 'Memproses…' : 'Bayar sekarang' }}
                </Button>
            </div>
            <p
                class="inline-flex items-center gap-2 text-xs text-muted-foreground"
            >
                <ShieldCheck class="size-4" aria-hidden="true" />
                Transaksi aman dan terenkripsi
            </p>
        </div>
    </div>
</template>
