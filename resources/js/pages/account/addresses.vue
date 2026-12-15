<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { Check, MapPin, Pencil, Plus, Trash2 } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';
import AddressController from '@/actions/App/Http/Controllers/Account/AddressController';
import AuthSelectField from '@/components/auth/auth-select-field.vue';
import AuthSubmitButton from '@/components/auth/auth-submit-button.vue';
import AuthTextField from '@/components/auth/auth-text-field.vue';
import EmptyState from '@/components/shop/empty-state.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { cn } from '@/lib/utils';
import { AddressType } from '@/types/shop';
import type {
    Address,
    AddressDestinationFields,
    ShippingCapabilities,
} from '@/types/shop';

type CountryOption = { id: number; name: string; cca2: string };

type DestinationOption = {
    id?: string | number;
    destination_id?: string | number;
    label: string;
    city?: string | null;
    city_name?: string | null;
    state?: string | null;
    province_name?: string | null;
    postal_code?: string | null;
    zip_code?: string | null;
};

type AddressForm = {
    first_name: string;
    last_name: string;
    street_address: string;
    street_address_plus: string;
    postal_code: string;
    city: string;
    state: string;
    phone_number: string;
    country_id: number | null;
    type: AddressType;
    destination_id: string;
    destination_label: string;
    pin_point: string;
};

const props = defineProps<{
    addresses: Array<
        Address & { metadata?: AddressDestinationFields | string | null }
    >;
    countries: CountryOption[];
    shippingCapabilities?: ShippingCapabilities;
}>();

const editing = ref<Address | null>(null);
const open = ref<boolean>(false);
const hadInitialDestination = ref<boolean>(false);

const defaults: AddressForm = {
    first_name: '',
    last_name: '',
    street_address: '',
    street_address_plus: '',
    postal_code: '',
    city: '',
    state: '',
    phone_number: '',
    country_id: null,
    type: AddressType.SHIPPING,
    destination_id: '',
    destination_label: '',
    pin_point: '',
};

const form = useForm<AddressForm>({ ...defaults });

const destinationQuery = ref('');
const destinationResults = ref<DestinationOption[]>([]);
const destinationSearching = ref(false);
const destinationSearchError = ref<string | null>(null);
let destinationTimer: ReturnType<typeof setTimeout> | null = null;

watch(destinationQuery, (value) => {
    if (destinationTimer) {
        clearTimeout(destinationTimer);
    }

    const matchesSelected =
        Boolean(form.destination_id) &&
        (value === form.destination_label ||
            (!form.destination_label && value === form.destination_id));

    if (matchesSelected) {
        destinationSearchError.value = null;

        return;
    }

    if (form.destination_id) {
        form.destination_id = '';
        form.destination_label = '';
    }

    if (
        !props.shippingCapabilities?.destinationSearch ||
        value.trim().length < 2
    ) {
        destinationResults.value = [];
        destinationSearchError.value = null;

        return;
    }

    destinationTimer = setTimeout(async () => {
        destinationSearching.value = true;
        destinationSearchError.value = null;

        try {
            const res = await fetch(
                `/checkout/destinations?q=${encodeURIComponent(value.trim())}&limit=8`,
                {
                    headers: {
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    credentials: 'same-origin',
                },
            );
            const json = (await res.json().catch(() => ({}))) as {
                data?: DestinationOption[];
                message?: string;
            };

            if (!res.ok) {
                destinationResults.value = [];
                destinationSearchError.value =
                    typeof json.message === 'string' &&
                    json.message.trim() !== ''
                        ? json.message
                        : res.status === 429
                          ? 'Batas kuota pencarian destinasi harian sudah tercapai. Silakan coba lagi nanti.'
                          : 'Tidak dapat mencari lokasi saat ini.';

                return;
            }

            destinationResults.value = Array.isArray(json.data)
                ? json.data
                : [];
        } catch {
            destinationResults.value = [];
            destinationSearchError.value =
                'Tidak dapat mencari lokasi saat ini.';
        } finally {
            destinationSearching.value = false;
        }
    }, 300);
});

function pickDestination(opt: DestinationOption): void {
    const pickedId = opt.id ?? opt.destination_id;
    form.destination_id =
        pickedId !== undefined && pickedId !== null ? String(pickedId) : '';
    form.destination_label = opt.label;
    destinationQuery.value = opt.label;
    const city = opt.city ?? opt.city_name;
    const state = opt.state ?? opt.province_name;
    const postalCode = opt.postal_code ?? opt.zip_code;

    if (city) {
        form.city = city;
    }

    if (state) {
        form.state = state;
    }

    if (postalCode) {
        form.postal_code = postalCode;
    }

    destinationResults.value = [];
    destinationSearchError.value = null;
    form.clearErrors('destination_id');
}

function parseMeta(raw: unknown): AddressDestinationFields {
    if (typeof raw === 'string' && raw.trim() !== '') {
        try {
            return JSON.parse(raw) as AddressDestinationFields;
        } catch {
            return {};
        }
    }

    return (
        raw && typeof raw === 'object' ? raw : {}
    ) as AddressDestinationFields;
}

const countryOptions = computed(() =>
    props.countries.map((country) => ({
        value: String(country.id),
        label: country.name,
    })),
);

const countryId = computed({
    get: () => form.country_id?.toString() ?? '',
    set: (value: string) => {
        form.country_id = value ? Number(value) : null;
    },
});

const sortedAddresses = computed(() =>
    [...props.addresses].sort(
        (a, b) =>
            Number(Boolean(b.shipping_default)) -
            Number(Boolean(a.shipping_default)),
    ),
);

function regionLine(
    address: Address & { metadata?: AddressDestinationFields | string | null },
): string {
    const label = parseMeta(address.metadata).destination_label;

    if (label) {
        return label;
    }

    return [address.city, address.state, address.postal_code]
        .filter(Boolean)
        .join(', ');
}

const canSaveAddress = computed(
    () =>
        form.first_name.trim().length > 0 &&
        form.last_name.trim().length > 0 &&
        form.street_address.trim().length > 0 &&
        form.city.trim().length > 0 &&
        form.postal_code.trim().length > 0 &&
        form.phone_number.trim().length > 0 &&
        form.country_id !== null &&
        !form.processing,
);

function startCreate(): void {
    editing.value = null;
    hadInitialDestination.value = false;
    form.reset();
    Object.assign(form, defaults);

    if (props.countries.length === 1) {
        form.country_id = props.countries[0].id;
    }

    destinationQuery.value = '';
    destinationResults.value = [];
    destinationSearchError.value = null;
    open.value = true;
}

function startEdit(
    address: Address & { metadata?: AddressDestinationFields | string | null },
): void {
    editing.value = address;
    const meta = parseMeta(address.metadata);
    hadInitialDestination.value = Boolean(meta.destination_id);
    form.first_name = address.first_name ?? '';
    form.last_name = address.last_name;
    form.street_address = address.street_address;
    form.street_address_plus = address.street_address_plus ?? '';
    form.postal_code = address.postal_code;
    form.city = address.city;
    form.state = address.state ?? '';
    form.phone_number = address.phone_number ?? '';
    form.country_id = address.country_id;
    form.type = AddressType.SHIPPING;
    form.destination_id = meta.destination_id
        ? String(meta.destination_id)
        : '';
    form.destination_label = meta.destination_label ?? '';
    form.pin_point = meta.pin_point ?? '';
    destinationQuery.value = form.destination_label || form.destination_id;
    destinationResults.value = [];
    destinationSearchError.value = null;
    open.value = true;
}

function submit(): void {
    const opts = {
        preserveScroll: true,
        onSuccess: () => {
            open.value = false;
            editing.value = null;
            form.reset();
        },
    };

    if (editing.value) {
        const omitDestination =
            !props.shippingCapabilities?.destinationSearch ||
            (!hadInitialDestination.value && !form.destination_id);

        form.transform((data) => {
            if (!omitDestination) {
                return data;
            }

            const rest: Partial<AddressForm> = { ...data };
            delete rest.destination_id;
            delete rest.destination_label;

            return rest;
        }).patch(AddressController.update.url(editing.value.id), opts);
    } else {
        form.transform((data) => data).post(
            AddressController.store.url(),
            opts,
        );
    }
}

function destroy(address: Address): void {
    if (!window.confirm('Yakin ingin menghapus alamat ini?')) {
        return;
    }

    router.delete(AddressController.destroy.url(address.id), {
        preserveScroll: true,
    });
}

function setDefaultShipping(address: Address): void {
    router.patch(
        AddressController.setDefaultShipping.url(address.id),
        {},
        { preserveScroll: true },
    );
}
</script>

<template>
    <Head title="Alamat" />

    <div class="flex items-center justify-between gap-3">
        <p class="text-sm text-muted-foreground">Alamat pengiriman tersimpan</p>
        <Button
            type="button"
            variant="outline"
            size="sm"
            class="h-9 gap-1.5 px-3 text-xs font-semibold text-primary"
            @click="startCreate"
        >
            <Plus class="size-4" aria-hidden="true" />
            Tambah
        </Button>
    </div>

    <div class="mt-4 flex flex-col gap-3">
        <div v-if="addresses.length" class="flex flex-col gap-3">
            <Card
                v-for="address in sortedAddresses"
                :key="address.id"
                :class="
                    cn(
                        'gap-0 overflow-hidden py-0 shadow-none',
                        address.shipping_default
                            ? 'border-primary/40'
                            : 'border-border',
                    )
                "
            >
                <CardContent class="p-4">
                    <div class="flex items-center gap-2">
                        <MapPin
                            class="size-4 shrink-0 text-primary"
                            aria-hidden="true"
                        />
                        <h3
                            class="min-w-0 flex-1 truncate text-sm font-semibold text-foreground"
                        >
                            {{ address.first_name }} {{ address.last_name }}
                        </h3>
                        <span
                            v-if="address.shipping_default"
                            class="shrink-0 rounded-full bg-accent px-2.5 py-0.5 text-[11px] font-semibold text-primary"
                        >
                            Utama
                        </span>
                    </div>

                    <p
                        v-if="address.phone_number"
                        class="mt-2 text-[13px] font-medium text-foreground tabular-nums"
                    >
                        {{ address.phone_number }}
                    </p>

                    <address
                        class="mt-1 text-[13px] leading-5 text-muted-foreground not-italic"
                    >
                        <span class="block">
                            {{ address.street_address
                            }}<span v-if="address.street_address_plus"
                                >, {{ address.street_address_plus }}</span
                            >
                        </span>
                        <span class="block">{{ regionLine(address) }}</span>
                        <span v-if="address.country" class="block">{{
                            address.country.name
                        }}</span>
                    </address>

                    <div
                        class="mt-3.5 flex flex-wrap items-center gap-2 border-t border-border pt-3"
                    >
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            class="h-9 gap-1.5 px-3 text-xs font-semibold"
                            @click="startEdit(address)"
                        >
                            <Pencil class="size-3.5" aria-hidden="true" />
                            Ubah
                        </Button>
                        <Button
                            v-if="!address.shipping_default"
                            type="button"
                            variant="outline"
                            size="sm"
                            class="h-9 gap-1.5 border-primary/40 px-3 text-xs font-semibold text-primary hover:bg-accent hover:text-primary"
                            @click="setDefaultShipping(address)"
                        >
                            <Check class="size-3.5" aria-hidden="true" />
                            Jadikan utama
                        </Button>
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            class="h-9 gap-1.5 px-3 text-xs font-semibold text-destructive hover:bg-[var(--om-sale-soft)] hover:text-destructive"
                            @click="destroy(address)"
                        >
                            <Trash2 class="size-3.5" aria-hidden="true" />
                            Hapus
                        </Button>
                    </div>
                </CardContent>
            </Card>
        </div>

        <EmptyState
            v-else
            title="Belum ada alamat tersimpan"
            description="Tambahkan alamat pengiriman agar checkout lebih cepat."
            illustration="addresses-empty"
            class="py-8"
        >
            <template #action>
                <Button size="xl" type="button" @click="startCreate">
                    Tambah alamat
                </Button>
            </template>
        </EmptyState>
    </div>

    <Dialog v-model:open="open">
        <DialogContent
            class="storefront flex max-h-[90dvh] flex-col gap-0 overflow-hidden p-0 font-sans sm:max-w-lg"
        >
            <div class="border-b border-border px-6 py-4 pr-12">
                <DialogTitle
                    class="text-base font-semibold tracking-tight text-foreground"
                >
                    {{ editing ? 'Ubah alamat' : 'Tambah alamat' }}
                </DialogTitle>
                <DialogDescription class="mt-0.5 text-xs text-muted-foreground">
                    Alamat ini digunakan untuk pengiriman pesanan.
                </DialogDescription>
            </div>

            <form class="flex min-h-0 flex-1 flex-col" @submit.prevent="submit">
                <div class="flex-1 space-y-4 overflow-y-auto px-6 py-5">
                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <AuthTextField
                            id="first_name"
                            v-model="form.first_name"
                            label="Nama depan"
                            required
                            placeholder="Contoh: Budi"
                            :error="form.errors.first_name"
                        />
                        <AuthTextField
                            id="last_name"
                            v-model="form.last_name"
                            label="Nama belakang"
                            required
                            placeholder="Contoh: Santoso"
                            :error="form.errors.last_name"
                        />
                    </div>

                    <AuthTextField
                        id="phone_number"
                        v-model="form.phone_number"
                        label="Nomor HP"
                        required
                        type="tel"
                        placeholder="08xxxxxxxxxx"
                        :error="form.errors.phone_number"
                    />

                    <AuthTextField
                        id="street_address"
                        v-model="form.street_address"
                        label="Alamat lengkap"
                        required
                        placeholder="Nama jalan, nomor rumah, RT/RW"
                        :error="form.errors.street_address"
                    />

                    <AuthTextField
                        id="street_address_plus"
                        v-model="form.street_address_plus"
                        label="Detail alamat (opsional)"
                        placeholder="Apartemen, blok, patokan, lantai"
                        :error="form.errors.street_address_plus"
                    />

                    <div v-if="shippingCapabilities?.destinationSearch">
                        <div class="relative">
                            <AuthTextField
                                id="destination_query"
                                v-model="destinationQuery"
                                label="Kecamatan / Kode Pos tujuan"
                                autocomplete="off"
                                placeholder="Cari kecamatan atau kode pos"
                                hint="Ketik kecamatan atau kode pos, lalu pilih dari daftar."
                                :error="form.errors.destination_id"
                            />
                            <ul
                                v-if="destinationResults.length"
                                class="absolute top-[4.25rem] right-0 left-0 z-20 max-h-48 divide-y divide-border overflow-y-auto rounded-md border border-border bg-card text-xs shadow-md"
                            >
                                <li
                                    v-for="opt in destinationResults"
                                    :key="
                                        String(
                                            opt.id ??
                                                opt.destination_id ??
                                                opt.label,
                                        )
                                    "
                                    class="cursor-pointer px-3 py-2.5 text-foreground hover:bg-muted"
                                    @click="pickDestination(opt)"
                                >
                                    {{ opt.label }}
                                </li>
                            </ul>
                        </div>
                        <p
                            v-if="destinationSearching"
                            class="mt-1.5 text-xs text-muted-foreground"
                        >
                            Mencari lokasi…
                        </p>
                        <p
                            v-else-if="destinationSearchError"
                            class="mt-1.5 text-xs text-red-600"
                        >
                            {{ destinationSearchError }}
                        </p>
                    </div>

                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <AuthTextField
                            id="city"
                            v-model="form.city"
                            label="Kota / Kabupaten"
                            required
                            placeholder="Contoh: Jakarta Selatan"
                            :error="form.errors.city"
                        />
                        <AuthTextField
                            id="postal_code"
                            v-model="form.postal_code"
                            label="Kode pos"
                            required
                            inputmode="numeric"
                            placeholder="12150"
                            :error="form.errors.postal_code"
                        />
                    </div>

                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <AuthTextField
                            id="state"
                            v-model="form.state"
                            label="Provinsi"
                            placeholder="Contoh: DKI Jakarta"
                            :error="form.errors.state"
                        />
                        <AuthSelectField
                            id="country_id"
                            v-model="countryId"
                            label="Negara"
                            required
                            placeholder="Pilih negara"
                            :options="countryOptions"
                            :error="form.errors.country_id"
                        />
                    </div>

                    <AuthTextField
                        v-if="shippingCapabilities?.requiresCoordinates"
                        id="pin_point"
                        v-model="form.pin_point"
                        label="Koordinat Pin Point (opsional)"
                        placeholder="-6.200000,106.816666"
                        hint="Membantu kurir menemukan titik lokasi lebih akurat."
                        :error="form.errors.pin_point"
                    />
                </div>

                <div
                    class="flex items-center justify-end gap-2.5 border-t border-border bg-muted/30 px-6 py-3.5"
                >
                    <Button
                        type="button"
                        variant="outline"
                        class="h-[var(--om-control-height)] px-4 text-[13px] font-semibold"
                        @click="open = false"
                    >
                        Batal
                    </Button>
                    <AuthSubmitButton
                        class="!w-auto px-6"
                        label="Simpan"
                        :enabled="canSaveAddress"
                        :processing="form.processing"
                    />
                </div>
            </form>
        </DialogContent>
    </Dialog>
</template>
