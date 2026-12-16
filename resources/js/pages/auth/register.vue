<script setup lang="ts">
import { Form, Head, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AuthPasswordField from '@/components/auth/auth-password-field.vue';
import AuthSubmitButton from '@/components/auth/auth-submit-button.vue';
import AuthTextField from '@/components/auth/auth-text-field.vue';
import { login } from '@/routes';
import { store } from '@/routes/register';

defineProps<{
    passwordRules: string;
}>();

defineOptions({
    layout: {
        title: 'Daftar',
        description:
            'Buat akun untuk belanja lebih mudah, simpan alamat, dan pantau pesanan.',
        actionLabel: 'Masuk',
        actionHref: login.url(),
        footerPrompt: 'Sudah punya akun?',
        illustration: 'intro-checkout',
        brandTitle: 'Mulai belanja di OceanMall dalam 1 menit',
        brandSubtitle:
            'Satu akun untuk web dan aplikasi, keranjang dan pesananmu selalu sinkron.',
    },
});

const legal = computed(() => usePage().props.shop?.legal ?? null);

const firstName = ref('');
const lastName = ref('');
const email = ref('');
const password = ref('');
const passwordConfirmation = ref('');
const phoneNumber = ref('');
const phoneTouched = ref(false);

// Same check the mobile app does: 8 to 15 digits, spaces, dashes and parentheses ignored.
const phoneValidationError = computed<string | null>(() => {
    const raw = phoneNumber.value.trim();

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
        firstName.value.trim().length > 0 &&
        lastName.value.trim().length > 0 &&
        email.value.trim().length > 0 &&
        phoneValidationError.value === null &&
        password.value.length > 0 &&
        passwordConfirmation.value.length > 0,
);
</script>

<template>
    <Head title="Daftar" />

    <Form
        v-bind="store.form()"
        :reset-on-success="['password', 'password_confirmation']"
        v-slot="{ errors, processing }"
        class="flex flex-col gap-3.5"
    >
        <div class="grid grid-cols-2 gap-2.5">
            <AuthTextField
                id="first_name"
                v-model="firstName"
                label="Nama depan"
                type="text"
                name="first_name"
                required
                autofocus
                autocomplete="given-name"
                placeholder="Nama depan *"
                :error="errors.first_name"
            />

            <AuthTextField
                id="last_name"
                v-model="lastName"
                label="Nama belakang"
                type="text"
                name="last_name"
                required
                autocomplete="family-name"
                placeholder="Nama belakang *"
                :error="errors.last_name"
            />
        </div>

        <AuthTextField
            id="email"
            v-model="email"
            label="Email"
            type="email"
            name="email"
            required
            autocomplete="email"
            placeholder="Masukkan emailmu *"
            :error="errors.email"
        />

        <AuthTextField
            id="phone_number"
            v-model="phoneNumber"
            label="Nomor HP"
            type="tel"
            name="phone_number"
            inputmode="tel"
            autocomplete="tel"
            maxlength="20"
            placeholder="0812 3456 7890"
            hint="Opsional. Dipakai kurir saat pengiriman. Bisa dilengkapi nanti di Profil."
            :error="
                errors.phone_number ??
                (phoneTouched ? (phoneValidationError ?? undefined) : undefined)
            "
            @blur="phoneTouched = true"
        />

        <AuthPasswordField
            id="password"
            v-model="password"
            label="Password"
            name="password"
            required
            autocomplete="new-password"
            placeholder="Buat passwordmu *"
            show-minimum
            :passwordrules="passwordRules"
            :error="errors.password"
        />

        <AuthPasswordField
            id="password_confirmation"
            v-model="passwordConfirmation"
            label="Konfirmasi password"
            name="password_confirmation"
            required
            autocomplete="new-password"
            placeholder="Ulangi passwordmu *"
            :passwordrules="passwordRules"
            :error="errors.password_confirmation"
        />

        <AuthSubmitButton
            class="mt-1"
            label="Daftar"
            :enabled="canSubmit"
            :processing="processing"
            data-test="register-user-button"
        />

        <p
            v-if="legal"
            class="text-center text-[12px] leading-5 text-muted-foreground"
        >
            Dengan mendaftar, kamu menyetujui
            <a :href="legal.terms" class="font-semibold text-[var(--om-navy)]"
                >Syarat &amp; Ketentuan</a
            >
            dan
            <a :href="legal.privacy" class="font-semibold text-[var(--om-navy)]"
                >Kebijakan Privasi</a
            >
            OceanMall.
        </p>
    </Form>
</template>
