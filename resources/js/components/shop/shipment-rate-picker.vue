<script setup lang="ts">
import { Truck } from 'lucide-vue-next';
import { computed } from 'vue';
import SelectableCard from '@/components/shop/selectable-card.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { RadioGroup } from '@/components/ui/radio-group';
import { formatMoney } from '@/lib/format';
import type { DeliveryOption } from '@/types/shop';

type ShipmentPackage = {
    inventory_id: number;
    inventory_name: string;
    lines: Array<{
        purchasable_type: string;
        purchasable_id: number;
        qty: number;
    }>;
};

const props = defineProps<{
    packages: ShipmentPackage[];
    deliveryOptionsByShipment: Record<number | string, DeliveryOption[]>;
    modelValue: Record<number | string, string>;
    emptyHint?: string | null;
    /** The store sells COD: only then a courier's COD badge is shown. */
    codOffered: boolean;
}>();

const emit = defineEmits<{
    'update:modelValue': [value: Record<number | string, string>];
}>();

const selected = computed<Record<number | string, string>>(
    () => props.modelValue,
);

function selectRate(inventoryId: number, serviceCode: unknown): void {
    if (typeof serviceCode !== 'string' || serviceCode === '') {
return;
}

    emit('update:modelValue', {
        ...selected.value,
        [inventoryId]: serviceCode,
    });
}

function selectedRateFor(inventoryId: number): string {
    return String(selected.value[inventoryId] ?? '');
}

function optionsFor(inventoryId: number): DeliveryOption[] {
    return props.deliveryOptionsByShipment[inventoryId] ?? [];
}

const totalShipping = computed<number>(() => {
    let sum = 0;

    for (const pkg of props.packages) {
        const code = selected.value[pkg.inventory_id];

        if (!code) {
continue;
}

        const opt = optionsFor(pkg.inventory_id).find(
            (o) => String(o.service_code) === String(code),
        );

        if (opt) {
sum += opt.amount;
}
    }

    return sum;
});

const totalCurrency = computed<string>(() => {
    for (const pkg of props.packages) {
        const code = selected.value[pkg.inventory_id];

        if (!code) {
continue;
}

        const opt = optionsFor(pkg.inventory_id).find(
            (o) => String(o.service_code) === String(code),
        );

        if (opt?.currency) {
return opt.currency;
}
    }

    return 'IDR';
});

const allSelected = computed<boolean>(() =>
    props.packages.every((pkg) => Boolean(selected.value[pkg.inventory_id])),
);

function formatCourierTitle(option: DeliveryOption): string {
    const carrier =
        option.carrier_name ||
        (option.carrier_code ? option.carrier_code.toUpperCase() : '');

    if (!carrier) {
return option.service_name;
}

    if (option.service_name.toLowerCase().includes(carrier.toLowerCase())) {
        return option.service_name;
    }

    return `${carrier} - ${option.service_name}`;
}

// The line under the courier's name: what the service is and how long it takes,
// without a description that only repeats the service name ("Layanan SPXSTD").
function courierDetail(option: DeliveryOption): string {
    const description = (option.description ?? '').trim();
    const named = description.replace(/^layanan\s+/i, '').toLowerCase();
    const repeats =
        named === option.service_name.toLowerCase() ||
        formatCourierTitle(option).toLowerCase().includes(named);

    return [
        option.estimated_days ? `Estimasi ${option.estimated_days} hari` : '',
        repeats ? '' : description,
    ]
        .filter(Boolean)
        .join(' · ');
}

function rateCodStatus(option: DeliveryOption): boolean | null {
    if (!props.codOffered) {
        return null;
    }

    if (
        option.is_cod === false ||
        option.kiriminaja_cod === false ||
        option.available_for_cash_on_delivery === false
    ) {
        return false;
    }

    if (
        option.is_cod === true ||
        option.kiriminaja_cod === true ||
        option.available_for_cash_on_delivery === true
    ) {
        return true;
    }

    return null;
}
</script>

<template>
    <div class="flex flex-col gap-6">
        <section
            v-for="(pkg, pkgIndex) in packages"
            :key="pkg.inventory_id"
            class="flex flex-col gap-3"
        >
            <h3 class="text-sm font-medium text-foreground">
                Paket {{ pkgIndex + 1 }} · {{ pkg.inventory_name }}
            </h3>

            <Alert v-if="!optionsFor(pkg.inventory_id).length" variant="warning">
                <AlertDescription class="text-sm text-current">
                    {{
                        emptyHint ||
                        'Belum ada opsi pengiriman untuk paket ini. Periksa lagi alamat pengiriman atau hubungi kami.'
                    }}
                </AlertDescription>
            </Alert>

            <RadioGroup
                v-else
                :model-value="selectedRateFor(pkg.inventory_id)"
                class="flex flex-col gap-2"
                @update:model-value="
                    (value) => selectRate(pkg.inventory_id, value)
                "
            >
                <SelectableCard
                    v-for="option in optionsFor(pkg.inventory_id)"
                    :key="String(option.service_code)"
                    :id="`shipment_rate_${pkg.inventory_id}_${option.service_code}`"
                    :value="String(option.service_code)"
                    class="items-center"
                >
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                        <div
                            class="flex h-10 w-16 shrink-0 items-center justify-center rounded-md border border-border bg-white p-1"
                        >
                            <img
                                v-if="option.carrier_logo"
                                :src="option.carrier_logo"
                                :alt="option.carrier_name ?? ''"
                                class="max-h-full max-w-full object-contain"
                                loading="lazy"
                            />
                            <Truck v-else class="size-5 text-muted-foreground" />
                        </div>
                        <div class="flex min-w-0 flex-1 basis-40 flex-col gap-1">
                            <div
                                class="flex flex-wrap items-baseline justify-between gap-x-3"
                            >
                                <span
                                    class="min-w-0 text-sm font-medium break-words text-foreground"
                                >
                                    {{ formatCourierTitle(option) }}
                                </span>
                                <span
                                    class="shrink-0 text-sm font-semibold text-foreground tabular-nums"
                                >
                                    {{
                                        formatMoney(option.amount, option.currency)
                                    }}
                                </span>
                            </div>
                            <div
                                class="flex min-h-5 flex-wrap items-center justify-between gap-x-3"
                            >
                                <span
                                    class="min-w-0 text-xs break-words text-muted-foreground"
                                >
                                    {{ courierDetail(option) }}
                                </span>
                                <Badge
                                    v-if="rateCodStatus(option) === true"
                                    variant="secondary"
                                    class="shrink-0"
                                >
                                    Bisa COD
                                </Badge>
                                <Badge
                                    v-else-if="rateCodStatus(option) === false"
                                    variant="outline"
                                    class="shrink-0 text-muted-foreground"
                                >
                                    Tidak bisa COD
                                </Badge>
                            </div>
                        </div>
                    </div>
                </SelectableCard>
            </RadioGroup>
        </section>

        <div
            v-if="packages.length > 1 && allSelected"
            class="flex items-center justify-between gap-3 border-t border-border pt-4 text-sm"
        >
            <span class="text-muted-foreground">Total ongkir</span>
            <span class="font-semibold text-foreground tabular-nums">{{
                formatMoney(totalShipping, totalCurrency)
            }}</span>
        </div>
    </div>
</template>
