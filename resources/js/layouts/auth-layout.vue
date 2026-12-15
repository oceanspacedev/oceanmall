<script setup lang="ts">
import AuthLayout from '@/layouts/auth/auth-simple-layout.vue';
import type { AuthIllustration } from '@/layouts/auth/auth-simple-layout.vue';

withDefaults(
    defineProps<{
        title?: string;
        description?: string;
        actionLabel?: string;
        actionHref?: string;
        footerPrompt?: string;
        illustration?: AuthIllustration;
        brandTitle?: string;
        brandSubtitle?: string;
    }>(),
    {
        title: '',
        description: '',
        actionLabel: '',
        actionHref: '',
        footerPrompt: '',
        illustration: 'intro-discover',
        brandTitle: '',
        brandSubtitle: '',
    },
);
</script>

<template>
    <AuthLayout
        :title="title"
        :description="description"
        :action-label="actionLabel"
        :action-href="actionHref"
        :footer-prompt="footerPrompt"
        :illustration="illustration"
        :brand-title="brandTitle"
        :brand-subtitle="brandSubtitle"
    >
        <slot />
    </AuthLayout>
</template>
