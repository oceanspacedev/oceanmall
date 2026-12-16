<script lang="ts">
export type EmptyIllustration =
    | 'addresses-empty'
    | 'cart-empty'
    | 'catalog-empty'
    | 'load-error'
    | 'notifications-empty'
    | 'offline'
    | 'orders-empty'
    | 'search-empty';
</script>

<script setup lang="ts">
import type { Component } from 'vue';
import { Button } from '@/components/ui/button';
import {
    Empty,
    EmptyContent,
    EmptyDescription,
    EmptyHeader,
    EmptyMedia,
    EmptyTitle,
} from '@/components/ui/empty';
import { cn } from '@/lib/utils';

withDefaults(
    defineProps<{
        title: string;
        description?: string;
        icon?: Component;
        /** Brand illustration (public/images/illustrations), the same set the app uses. */
        illustration?: EmptyIllustration;
        compact?: boolean;
        actionLabel?: string;
        class?: string;
    }>(),
    {
        description: undefined,
        icon: undefined,
        illustration: undefined,
        compact: false,
        actionLabel: undefined,
        class: undefined,
    },
);

const emit = defineEmits<{
    action: [];
}>();
</script>

<template>
    <Empty :class="cn('border-0 py-16', $props.class)" role="status">
        <EmptyHeader>
            <img
                v-if="illustration"
                :src="`/images/illustrations/${illustration}.svg`"
                alt=""
                aria-hidden="true"
                :class="
                    cn(
                        'mb-1 object-contain',
                        compact ? 'h-[84px] w-28' : 'h-[120px] w-40',
                    )
                "
            />
            <EmptyMedia v-else-if="icon" variant="icon">
                <component :is="icon" aria-hidden="true" />
            </EmptyMedia>
            <EmptyTitle>{{ title }}</EmptyTitle>
            <EmptyDescription v-if="description">
                {{ description }}
            </EmptyDescription>
        </EmptyHeader>
        <EmptyContent v-if="actionLabel || $slots.action">
            <Button
                v-if="actionLabel"
                type="button"
                variant="outline"
                size="xl"
                @click="emit('action')"
            >
                {{ actionLabel }}
            </Button>
            <slot name="action" />
        </EmptyContent>
    </Empty>
</template>
