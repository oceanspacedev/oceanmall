<script setup lang="ts">
import { Form, Head } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AuthSubmitButton from '@/components/auth/auth-submit-button.vue';
import AuthTextField from '@/components/auth/auth-text-field.vue';
import { login } from '@/routes';
import { email as emailRoute } from '@/routes/password';

defineOptions({
    layout: {
        title: 'Lupa kata sandi',
        description:
            'Masukkan email akunmu. Kami kirim tautan untuk mengatur ulang kata sandi.',
        actionLabel: 'Masuk',
        actionHref: login.url(),
        footerPrompt: 'Sudah ingat kata sandimu?',
        illustration: 'intro-delivery',
        brandTitle: 'Akses akunmu kembali dengan aman',
        brandSubtitle:
            'Buka tautan yang kami kirim ke emailmu, buat kata sandi baru, lalu masuk lagi.',
    },
});

defineProps<{
    status?: string;
}>();

const email = ref('');
const canSubmit = computed(() => email.value.trim().length > 0);
</script>

<template>
    <Head title="Lupa kata sandi" />

    <div
        v-if="status"
        class="mb-4 rounded-md bg-om-success-soft px-4 py-3 text-sm text-om-success"
    >
        {{ status }}
    </div>

    <Form
        v-bind="emailRoute.form()"
        v-slot="{ errors, processing }"
        class="flex flex-col gap-4"
    >
        <AuthTextField
            id="email"
            v-model="email"
            label="Email"
            type="email"
            name="email"
            autocomplete="email"
            autofocus
            :error="errors.email"
        />

        <AuthSubmitButton
            class="mt-2"
            label="Kirim tautan"
            :enabled="canSubmit"
            :processing="processing"
            data-test="email-password-reset-link-button"
        />
    </Form>
</template>
