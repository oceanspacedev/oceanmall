<script setup lang="ts">
import { Form, Head } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AuthPasswordField from '@/components/auth/auth-password-field.vue';
import AuthSubmitButton from '@/components/auth/auth-submit-button.vue';
import { store } from '@/routes/password/confirm';

defineOptions({
    layout: {
        title: 'Konfirmasi kata sandi',
        description:
            'Halaman ini dilindungi. Masukkan kata sandimu untuk melanjutkan.',
        illustration: 'intro-checkout',
    },
});

const password = ref('');
const canSubmit = computed(() => password.value.length > 0);
</script>

<template>
    <Head title="Konfirmasi kata sandi" />

    <Form
        v-bind="store.form()"
        reset-on-success
        v-slot="{ errors, processing }"
        class="flex flex-col gap-4"
    >
        <AuthPasswordField
            id="password"
            v-model="password"
            label="Kata sandi"
            name="password"
            autocomplete="current-password"
            autofocus
            :error="errors.password"
        />

        <AuthSubmitButton
            class="mt-2"
            label="Konfirmasi"
            :enabled="canSubmit"
            :processing="processing"
            data-test="confirm-password-button"
        />
    </Form>
</template>
