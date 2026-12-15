<script setup lang="ts">
import { Eye, EyeOff } from 'lucide-vue-next';
import { computed, ref, useAttrs } from 'vue';
import InputError from '@/components/input-error.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { cn } from '@/lib/utils';

defineOptions({ inheritAttrs: false });

const props = defineProps<{
    id: string;
    label: string;
    modelValue?: string;
    error?: string;
    required?: boolean;
    passwordrules?: string;
    showMinimum?: boolean;
}>();

const hint = computed(() => {
    if (!props.showMinimum) {
        return undefined;
    }

    const rules = props.passwordrules ?? '';
    const minimum = rules.match(/minlength:\s*(\d+)/)?.[1];

    if (!minimum) {
        return undefined;
    }

    const classes = [
        ['required: upper', 'huruf besar'],
        ['required: lower', 'huruf kecil'],
        ['required: digit', 'angka'],
        ['required: special', 'simbol'],
    ]
        .filter(([rule]) => rules.includes(rule))
        .map(([, label]) => label);

    if (classes.length === 0) {
        return `Minimal ${minimum} karakter`;
    }

    const list =
        classes.length === 1
            ? classes[0]
            : `${classes.slice(0, -1).join(', ')}, dan ${classes[classes.length - 1]}`;

    return `Minimal ${minimum} karakter dengan ${list}`;
});

const emit = defineEmits<{
    'update:modelValue': [value: string];
}>();

const attrs = useAttrs();
const showPassword = ref(false);

const fallthrough = computed(() => {
    const copy = { ...attrs } as Record<string, unknown>;
    delete copy.class;
    delete copy.type;

    return copy;
});

const inputClass = computed(() =>
    cn(
        'h-[var(--om-control-height)] pr-10 text-[13px] shadow-none',
        attrs.class as string,
    ),
);
</script>

<template>
    <div class="flex flex-col gap-1.5">
        <div class="flex items-center gap-1">
            <Label :for="id">{{ label }}</Label>
            <span
                v-if="required"
                class="text-sm leading-none text-red-500"
                aria-hidden="true"
                >*</span
            >
        </div>
        <div class="relative">
            <Input
                :id="id"
                :model-value="modelValue"
                :type="showPassword ? 'text' : 'password'"
                v-bind="fallthrough"
                :class="inputClass"
                :aria-invalid="Boolean(error) || undefined"
                :passwordrules="passwordrules"
                :aria-describedby="hint ? `${id}-hint` : undefined"
                @update:model-value="
                    emit('update:modelValue', String($event ?? ''))
                "
            />
            <Button
                type="button"
                variant="ghost"
                size="icon-sm"
                class="absolute inset-y-0 right-1 my-auto text-primary"
                :aria-label="
                    showPassword
                        ? 'Sembunyikan kata sandi'
                        : 'Tampilkan kata sandi'
                "
                tabindex="-1"
                @click="showPassword = !showPassword"
            >
                <EyeOff v-if="showPassword" />
                <Eye v-else />
            </Button>
        </div>
        <p
            v-if="hint"
            :id="`${id}-hint`"
            class="text-[12px] text-muted-foreground"
        >
            {{ hint }}
        </p>
        <InputError :message="error" />
    </div>
</template>
