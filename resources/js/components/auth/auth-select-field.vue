<script setup lang="ts">
import { computed } from 'vue';
import InputError from '@/components/input-error.vue';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectGroup,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { cn } from '@/lib/utils';

const props = defineProps<{
    id: string;
    label: string;
    modelValue?: string;
    error?: string;
    placeholder?: string;
    options: Array<{ value: string; label: string }>;
    class?: string;
    required?: boolean;
}>();

const emit = defineEmits<{
    'update:modelValue': [value: string];
}>();

const selected = computed(() => props.modelValue ?? '');

function onUpdate(value: unknown): void {
    if (typeof value !== 'string') {
        return;
    }

    emit('update:modelValue', value);
}
</script>

<template>
    <div class="flex flex-col gap-2">
        <div class="flex items-center gap-1">
            <Label :for="id">{{ label }}</Label>
            <span
                v-if="required"
                class="text-sm leading-none text-om-sale-text"
                aria-hidden="true"
                >*</span
            >
        </div>
        <Select
            :model-value="selected || undefined"
            @update:model-value="onUpdate"
        >
            <SelectTrigger
                :id="id"
                :class="
                    cn(
                        'h-11 w-full data-[size=default]:h-11',
                        !selected && 'text-muted-foreground',
                        props.class,
                    )
                "
                :aria-invalid="Boolean(error) || undefined"
            >
                <SelectValue :placeholder="placeholder ?? 'Pilih'" />
            </SelectTrigger>
            <SelectContent >
                <SelectGroup>
                    <SelectItem
                        v-for="option in options"
                        :key="option.value"
                        :value="option.value"
                    >
                        {{ option.label }}
                    </SelectItem>
                </SelectGroup>
            </SelectContent>
        </Select>
        <InputError :message="error" />
    </div>
</template>
