<script setup lang="ts">
defineProps<{
    message?: string;
}>();
</script>

<template>
    <div v-show="message">
        <p class="text-sm text-om-sale-text dark:text-om-sale-text">
            {{ message }}
        </p>
    </div>
</template>
