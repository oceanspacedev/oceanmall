<script setup lang="ts">
import type { BundleItem } from '@/types/shop';

defineProps<{
    items: BundleItem[];
}>();
</script>

<template>
    <ul class="flex flex-col gap-1">
        <li
            v-for="(item, index) in items"
            :key="index"
            class="flex gap-1.5 wrap-anywhere"
        >
            <span class="shrink-0 tabular-nums">{{ item.quantity }} ×</span>
            <span class="min-w-0">{{ item.name }}</span>
        </li>
    </ul>
</template>
