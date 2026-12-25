<script setup lang="ts">
import { Truck } from 'lucide-vue-next';
import { computed } from 'vue';
import SelectableCard from '@/components/shop/selectable-card.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import {
    Card,
    CardContent,
    CardFooter,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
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
        <Card
            v-for="(pkg, pkgIndex) in packages"
            :key="pkg.inventory_id"
            class="gap-0 rounded-md border-border bg-card py-0 text-card-foreground shadow-none"
        >
            <CardHeader class="flex flex-row items-center gap-2 p-4 pb-0">
                <Badge variant="secondary">Paket {{ pkgIndex + 1 }}</Badge>
                <CardTitle class="text-sm">
                    {{ pkg.inventory_name }}
                </CardTitle>
            </CardHeader>

            <CardContent class="p-4">
                <Alert
                    v-if="!optionsFor(pkg.inventory_id).length"
                    variant="warning"
                >
                    <AlertDescription class="text-sm text-current">
                        {{
                            emptyHint ||
                            'Belum ada opsi pengiriman untuk paket ini. Silakan periksa kembali alamat pengiriman atau hubungi kami.'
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
                        class="items-center p-3"
                    >
                        <div class="flex items-center justify-between gap-4">
                            <div class="flex items-center gap-3">
                                <div
                                    class="flex items-center justify-center h-10 w-16 rounded-md bg-white border border-border/60 p-1.5 shrink-0 shadow-2xs"
                                >
                                    <img
                                        v-if="option.carrier_logo"
                                        :src="option.carrier_logo"
                                        :alt="option.carrier_name ?? ''"
                                        class="max-h-full max-w-full object-contain"
                                        loading="lazy"
                                    />
                                    <Truck
                                        v-else
                                        class="size-5 text-muted-foreground"
                                    />
                                </div>
                                <div class="flex flex-col">
                                    <div class="flex flex-wrap items-center gap-1.5">
                                        <span
                                            class="text-sm font-medium text-foreground"
                                        >
                                            {{ formatCourierTitle(option) }}
                                        </span>
                                        <Badge
                                            v-if="rateCodStatus(option) === true"
                                            variant="secondary"
                                            class="text-[10px]"
                                        >
                                            Bisa COD
                                        </Badge>
                                        <Badge
                                            v-else-if="rateCodStatus(option) === false"
                                            variant="outline"
                                            class="text-[10px] text-muted-foreground"
                                        >
                                            Tidak bisa COD
                                        </Badge>
                                    </div>
                                    <span
                                        v-if="option.description"
                                        class="text-xs text-muted-foreground font-normal"
                                    >
                                        {{ option.description }}
                                    </span>
                                    <span
                                        v-if="option.estimated_days"
                                        class="text-[11px] text-muted-foreground/80"
                                    >
                                        Estimasi: {{ option.estimated_days }} hari
                                    </span>
                                </div>
                            </div>
                            <span
                                class="shrink-0 text-sm font-medium text-foreground"
                            >
                                {{
                                    formatMoney(option.amount, option.currency)
                                }}
                            </span>
                        </div>
                    </SelectableCard>
                </RadioGroup>
            </CardContent>
        </Card>

        <Card
            v-if="packages.length > 1 && allSelected"
            class="gap-0 rounded-md border-border bg-muted py-0 text-card-foreground shadow-none"
        >
            <CardFooter class="justify-between px-4 py-3 text-sm">
                <span class="text-muted-foreground">Total ongkir</span>
                <span class="font-semibold text-foreground">{{
                    formatMoney(totalShipping, totalCurrency)
                }}</span>
            </CardFooter>
        </Card>
    </div>
</template>
