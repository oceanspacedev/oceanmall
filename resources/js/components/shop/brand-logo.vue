<script setup lang="ts">
import type { HTMLAttributes } from 'vue';
import { cn } from '@/lib/utils';

defineProps<{ class?: HTMLAttributes['class'] }>();
</script>

<!--
    The mark with the official wordmark beside it, half its height, as in the app
    (mobile/components/brand-logo.tsx). Set the height with a class: h-8 is 32 px.
    Both images come from mobile/scripts/brand-assets.js and public/images.
-->
<template>
    <span :class="cn('inline-flex h-8 shrink-0 items-center gap-2', $props.class)">
        <img
            src="/images/logo-icon-transparent.png"
            alt=""
            class="aspect-square h-full w-auto object-contain"
        />
        <img
            src="/images/logo-wordmark.png"
            alt="OceanMall"
            width="466"
            height="54"
            class="h-1/2 w-auto"
        />
    </span>
</template>
