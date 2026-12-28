<script setup lang="ts">
import { Form, Head } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AuthPasswordField from '@/components/auth/auth-password-field.vue';
import AuthSubmitButton from '@/components/auth/auth-submit-button.vue';
import AuthTextField from '@/components/auth/auth-text-field.vue';
import { update } from '@/routes/password';

defineOptions({
    layout: {
        title: 'Atur ulang kata sandi',
        description: 'Buat kata sandi baru untuk akunmu.',
        illustration: 'intro-delivery',
        brandTitle: 'Satu langkah lagi untuk masuk',
        brandSubtitle:
            'Setelah disimpan, kamu bisa langsung masuk kembali ke akun OceanMall-mu.',
    },
});

const props = defineProps<{
    token: string;
    email: string;
    passwordRules: string;
}>();

const inputEmail = ref(props.email);
const password = ref('');
const passwordConfirmation = ref('');

const canSubmit = computed(
    () => password.value.length > 0 && passwordConfirmation.value.length > 0,
);
</script>

<template>
    <Head title="Atur ulang kata sandi" />

    <Form
        v-bind="update.form()"
        :transform="(data) => ({ ...data, token, email })"
        :reset-on-success="['password', 'password_confirmation']"
        v-slot="{ errors, processing }"
        class="flex flex-col gap-4"
    >
        <AuthTextField
            id="email"
            v-model="inputEmail"
            label="Email"
            type="email"
            name="email"
            autocomplete="email"
            readonly
            class="bg-muted text-muted-foreground"
            :error="errors.email"
        />

        <AuthPasswordField
            id="password"
            v-model="password"
            label="Kata sandi baru"
            name="password"
            autocomplete="new-password"
            autofocus
            show-minimum
            :passwordrules="passwordRules"
            :error="errors.password"
        />

        <AuthPasswordField
            id="password_confirmation"
            v-model="passwordConfirmation"
            label="Ulangi kata sandi baru"
            name="password_confirmation"
            autocomplete="new-password"
            :passwordrules="passwordRules"
            :error="errors.password_confirmation"
        />

        <AuthSubmitButton
            class="mt-2"
            label="Simpan kata sandi"
            :enabled="canSubmit"
            :processing="processing"
            data-test="reset-password-button"
        />
    </Form>
</template>
