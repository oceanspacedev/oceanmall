<script setup lang="ts">
import { computed, useAttrs } from 'vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { cn } from '@/lib/utils';

defineOptions({ inheritAttrs: false });

defineProps<{
    label: string;
    enabled: boolean;
    processing?: boolean;
}>();

// Full width unless the caller says otherwise ("sm:w-auto"): cn() lets its class win.
const attrs = useAttrs();
const fallthrough = computed(() => {
    const copy = { ...attrs } as Record<string, unknown>;
    delete copy.class;

    return copy;
});
const buttonClass = computed(() => cn('w-full', attrs.class as string));
</script>

<template>
    <Button
        type="submit"
        size="xl"
        v-bind="fallthrough"
        :class="buttonClass"
        :disabled="processing || !enabled"
    >
        <Spinner v-if="processing" class="text-current" />
        <span v-else>{{ label }}</span>
    </Button>
</template>
