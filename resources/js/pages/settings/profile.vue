<script setup lang="ts">
import { Head, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AuthPasswordField from '@/components/auth/auth-password-field.vue';
import AuthSelectField from '@/components/auth/auth-select-field.vue';
import AuthSubmitButton from '@/components/auth/auth-submit-button.vue';
import AuthTextField from '@/components/auth/auth-text-field.vue';
import { Dialog, DialogContent, DialogTitle } from '@/components/ui/dialog';
import * as profileRoutes from '@/routes/profile';

type GenderOption = { value: string; label: string };

defineProps<{
    mustVerifyEmail?: boolean;
    status?: string;
    genders: GenderOption[];
}>();

const page = usePage();
const user = computed(
    () =>
        page.props.auth.user as {
            first_name?: string;
            last_name?: string;
            email?: string;
            gender?: string | null;
            phone_number?: string | null;
            email_verified_at?: string | null;
        } | null,
);

const form = useForm({
    first_name: user.value?.first_name ?? '',
    last_name: user.value?.last_name ?? '',
    gender: user.value?.gender ?? '',
    email: user.value?.email ?? '',
    phone_number: user.value?.phone_number ?? '',
    current_password: '',
});

// A new email asks for the password: the server refuses the change without it.
const emailChanged = computed(
    () => form.email.trim().toLowerCase() !== (user.value?.email ?? ''),
);

const phoneTouched = ref(false);

// Same check the mobile app does: 8 to 15 digits, spaces, dashes and parentheses ignored.
const phoneValidationError = computed<string | null>(() => {
    const raw = (form.phone_number ?? '').trim();

    if (raw === '') {
        return null;
    }

    if (raw.length > 20) {
        return 'Nomor HP terlalu panjang';
    }

    return /^\+?\d{8,15}$/.test(raw.replace(/[\s\-()]/g, ''))
        ? null
        : 'Nomor HP tidak valid';
});

const canSubmit = computed(
    () =>
        form.first_name.trim().length > 0 &&
        form.last_name.trim().length > 0 &&
        form.email.trim().length > 0 &&
        phoneValidationError.value === null &&
        (!emailChanged.value || form.current_password.length > 0) &&
        !form.processing,
);

function submit(): void {
    form.patch(profileRoutes.update.url(), {
        preserveScroll: true,
        onFinish: () => form.reset('current_password'),
    });
}

const deleteOpen = ref<boolean>(false);
const deleteForm = useForm({ password: '' });
const deleteAccountError = computed<string | undefined>(
    () => (deleteForm.errors as Record<string, string | undefined>).account,
);

const canDelete = computed(
    () => deleteForm.password.length > 0 && !deleteForm.processing,
);

function openDelete(): void {
    deleteForm.reset();
    deleteForm.clearErrors();
    deleteOpen.value = true;
}

function confirmDelete(): void {
    deleteForm.delete(profileRoutes.destroy.url(), {
        preserveScroll: true,
        onSuccess: () => (deleteOpen.value = false),
        onError: () => deleteForm.reset('password'),
    });
}
</script>

<template>
    <Head title="Profil" />

    <p class="mb-4 text-sm text-muted-foreground">
        Perbarui nama, email, dan nomor HP akunmu.
    </p>

    <form class="flex flex-col gap-4" @submit.prevent="submit">
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <AuthTextField
                id="first_name"
                v-model="form.first_name"
                label="Nama depan"
                type="text"
                required
                autocomplete="given-name"
                placeholder="Nama depan"
                :error="form.errors.first_name"
            />
            <AuthTextField
                id="last_name"
                v-model="form.last_name"
                label="Nama belakang"
                type="text"
                required
                autocomplete="family-name"
                placeholder="Nama belakang"
                :error="form.errors.last_name"
            />
        </div>

        <AuthSelectField
            id="gender"
            v-model="form.gender"
            label="Jenis kelamin"
            placeholder="Pilih jenis kelamin"
            :options="genders"
            :error="form.errors.gender"
        />

        <AuthTextField
            id="email"
            v-model="form.email"
            label="Email"
            type="email"
            required
            autocomplete="email"
            placeholder="Masukkan emailmu"
            :error="form.errors.email"
        />

        <AuthPasswordField
            v-if="emailChanged"
            id="current_password"
            v-model="form.current_password"
            label="Password saat ini"
            autocomplete="current-password"
            placeholder="Masukkan password untuk mengganti email"
            :error="form.errors.current_password"
        />

        <AuthTextField
            id="phone_number"
            v-model="form.phone_number"
            label="Nomor HP"
            type="tel"
            inputmode="tel"
            autocomplete="tel"
            maxlength="20"
            placeholder="0812 3456 7890"
            hint="Opsional. Dipakai kurir saat pengiriman."
            :error="
                form.errors.phone_number ??
                (phoneTouched ? (phoneValidationError ?? undefined) : undefined)
            "
            @blur="phoneTouched = true"
        />

        <div class="flex items-center gap-3">
            <AuthSubmitButton
                class="!w-auto px-6"
                label="Simpan"
                :enabled="canSubmit"
                :processing="form.processing"
            />
            <p
                v-if="form.recentlySuccessful"
                class="text-sm text-muted-foreground"
            >
                Tersimpan.
            </p>
        </div>
    </form>

    <div class="mt-10 border-t border-border pt-6">
        <h3 class="text-[13px] font-semibold text-foreground">Hapus akun</h3>
        <p class="mt-1 text-sm text-muted-foreground">
            Hapus akun dan seluruh datanya secara permanen.
        </p>
        <button
            type="button"
            class="mt-3 inline-flex h-10 items-center rounded-md px-4 text-[13px] font-semibold text-red-600 ring-1 ring-red-200"
            @click="openDelete"
        >
            Hapus akun
        </button>
    </div>

    <Dialog v-model:open="deleteOpen">
        <DialogContent class="storefront font-sans sm:max-w-lg">
            <DialogTitle>Hapus akun?</DialogTitle>
            <p class="mt-2 text-sm leading-5 text-muted-foreground">
                Setelah dihapus, semua data tidak bisa dikembalikan. Masukkan
                password untuk konfirmasi.
            </p>
            <form
                class="mt-5 flex flex-col gap-4"
                @submit.prevent="confirmDelete"
            >
                <AuthPasswordField
                    id="delete_password"
                    v-model="deleteForm.password"
                    label="Password"
                    autocomplete="current-password"
                    placeholder="Masukkan passwordmu"
                    :error="deleteForm.errors.password"
                />
                <p
                    v-if="deleteAccountError"
                    role="alert"
                    class="rounded-md bg-red-50 px-3 py-2 text-[13px] font-medium text-red-700 ring-1 ring-red-200"
                >
                    {{ deleteAccountError }}
                </p>
                <div class="flex justify-end gap-2">
                    <button
                        type="button"
                        class="om-action-muted px-3"
                        @click="deleteOpen = false"
                    >
                        Batal
                    </button>
                    <button
                        type="submit"
                        class="inline-flex h-10 items-center rounded-md bg-red-600 px-4 text-[13px] font-semibold text-white disabled:opacity-50"
                        :disabled="!canDelete"
                    >
                        Hapus akun
                    </button>
                </div>
            </form>
        </DialogContent>
    </Dialog>
</template>
