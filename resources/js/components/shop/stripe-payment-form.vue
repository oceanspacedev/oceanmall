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

        <div
            class="flex flex-col gap-3 border-t border-dashed border-input pt-4"
        >
            <div class="flex items-center justify-between gap-4">
                <div v-if="total !== undefined" class="flex flex-col">
                    <span class="text-xs text-muted-foreground"
                        >Total {{ totalTaxLabel }}</span
                    >
                    <span
                        class="text-[20px] font-semibold text-[var(--om-navy)] tabular-nums"
                        >{{ formatMoney(total, currency) }}</span
                    >
                </div>
                <Button
                    type="button"
                    size="xl"
                    class="h-11 rounded-lg px-6"
                    :disabled="submitting"
                    @click="pay"
                >
                    {{ submitting ? 'Memproses…' : 'Bayar sekarang' }}
                </Button>
            </div>
            <p
                class="inline-flex items-center gap-1.5 text-xs text-muted-foreground"
            >
                <ShieldCheck class="size-3.5 stroke-[1.5]" aria-hidden="true" />
                Transaksi aman dan terenkripsi
            </p>
        </div>
    </div>
</template>
