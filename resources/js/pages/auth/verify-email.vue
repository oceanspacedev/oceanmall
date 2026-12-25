<script setup lang="ts">
import { Form, Head, Link } from '@inertiajs/vue3';
import AuthSubmitButton from '@/components/auth/auth-submit-button.vue';
import { dashboard, logout } from '@/routes';
import { send } from '@/routes/verification';

defineOptions({
    layout: {
        title: 'Verifikasi email',
        description:
            'Buka email dari kami dan ketuk tautan verifikasi di dalamnya.',
        illustration: 'intro-delivery',
        brandTitle: 'Pastikan info pesanan sampai ke emailmu',
        brandSubtitle:
            'Verifikasi email membantu kami mengirim resi, nota, dan pembaruan pengiriman.',
    },
});

defineProps<{
    status?: string;
}>();
</script>

<template>
    <Head title="Verifikasi email" />

    <div
        v-if="status === 'verification-link-sent'"
        class="mb-4 rounded-md bg-om-success-soft px-4 py-3 text-sm text-om-success"
    >
        Tautan verifikasi baru sudah dikirim ke emailmu.
    </div>

    <Form
        v-bind="send.form()"
        v-slot="{ processing }"
        class="flex flex-col gap-2"
    >
        <AuthSubmitButton
            label="Kirim ulang email verifikasi"
            :enabled="true"
            :processing="processing"
        />

        <Link
            :href="dashboard.url()"
            class="om-action-primary mt-2 inline-flex h-11 items-center justify-center"
        >
            Lanjut ke akun dulu
        </Link>

        <Link
            :href="logout.url()"
            method="post"
            as="button"
            class="om-action-muted inline-flex h-11 cursor-pointer items-center justify-center"
        >
            Keluar
        </Link>
    </Form>
</template>
