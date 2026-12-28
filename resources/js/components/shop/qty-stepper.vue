<script setup lang="ts">
import { Minus, Plus } from 'lucide-vue-next';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';

const props = withDefaults(
    defineProps<{
        modelValue: number;
        min?: number;
        max?: number | null;
        disabled?: boolean;
        size?: 'sm' | 'md';
        class?: string;
    }>(),
    {
        min: 1,
        max: null,
        disabled: false,
        size: 'md',
        class: undefined,
    },
);

const emit = defineEmits<{
    'update:modelValue': [value: number];
}>();

function dec(): void {
    if (props.disabled || props.modelValue <= props.min) {
        return;
    }

    emit('update:modelValue', props.modelValue - 1);
}

function inc(): void {
    if (props.disabled) {
        return;
    }

    if (props.max !== null && props.modelValue >= props.max) {
        return;
    }

    emit('update:modelValue', props.modelValue + 1);
}

// More than allowed becomes the most allowed, in the box as well: it never
// shows a quantity the cart does not hold.
function onInput(event: Event): void {
    const input = event.target as HTMLInputElement;
    const typed = parseInt(input.value);

    if (isNaN(typed) || typed < props.min) {
        return;
    }

    const value = props.max === null ? typed : Math.min(typed, props.max);

    if (value !== typed) {
        input.value = String(value);
    }

    if (value !== props.modelValue) {
        emit('update:modelValue', value);
    }
}

// What was typed ends as the whole number that counts ("2.5", an empty box).
function onBlur(event: Event): void {
    const input = event.target as HTMLInputElement;
    const typed = parseInt(input.value);

    input.value = String(
        isNaN(typed) || typed < props.min
            ? props.modelValue
            : Math.min(typed, props.max ?? typed),
    );
}
</script>

<template>
    <div
        :class="
            cn(
                'inline-flex max-w-full items-center rounded-md border border-input bg-background',
                size === 'sm' ? 'h-8' : 'h-11',
                $props.class,
            )
        "
        role="group"
        aria-label="Jumlah"
    >
        <Button
            type="button"
            variant="ghost"
            :size="size === 'sm' ? 'icon-sm' : 'icon'"
            class="min-w-0 shrink rounded-none"
            :disabled="disabled || modelValue <= min"
            aria-label="Kurangi"
            @click="dec"
        >
            <Minus />
        </Button>
        <input
            :value="modelValue"
            type="number"
            :min="min"
            :max="max ?? undefined"
            :disabled="disabled"
            aria-label="Jumlah"
            class="w-12 min-w-0 border-none bg-transparent text-center font-medium text-foreground tabular-nums outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-inset"
            :class="size === 'sm' ? 'text-xs' : 'text-sm'"
            @input="onInput"
            @blur="onBlur"
        />
        <Button
            type="button"
            variant="ghost"
            :size="size === 'sm' ? 'icon-sm' : 'icon'"
            class="min-w-0 shrink rounded-none"
            :disabled="disabled || (max !== null && modelValue >= max)"
            aria-label="Tambah"
            @click="inc"
        >
            <Plus />
        </Button>
    </div>
</template>
