<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ChevronLeft, ChevronRight } from 'lucide-vue-next';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';

export type PageLink = {
    url: string | null;
    label: string;
    active: boolean;
};

const props = defineProps<{
    links: PageLink[];
    class?: string;
}>();

/** Laravel labels the ends "&laquo; Sebelumnya" and "Berikutnya &raquo;": the arrows become icons. */
function endLabel(label: string): string {
    return label.replace(/&laquo;|&raquo;|«|»/g, '').trim();
}

function end(index: number): 'previous' | 'next' | null {
    if (index === 0) {
        return 'previous';
    }

    return index === props.links.length - 1 ? 'next' : null;
}
</script>

<template>
    <nav
        v-if="links.length > 3"
        :class="cn('mt-6 flex flex-wrap items-center justify-center gap-1 lg:mt-8', $props.class)"
        aria-label="Halaman"
    >
        <template
            v-for="(link, index) in links"
            :key="`${link.label}-${link.url}`"
        >
            <Button
                v-if="link.url"
                as-child
                variant="ghost"
                :class="
                    cn(
                        'min-w-9 px-2 tabular-nums',
                        end(index) && 'sm:px-3',
                        link.active &&
                            'bg-primary text-primary-foreground hover:bg-primary/90 hover:text-primary-foreground',
                    )
                "
            >
                <Link
                    :href="link.url"
                    :aria-current="link.active ? 'page' : undefined"
                >
                    <ChevronLeft v-if="end(index) === 'previous'" />
                    <span v-if="end(index)" class="sr-only sm:not-sr-only">
                        {{ endLabel(link.label) }}
                    </span>
                    <span v-else v-html="link.label" />
                    <ChevronRight v-if="end(index) === 'next'" />
                </Link>
            </Button>
            <Button
                v-else
                type="button"
                variant="ghost"
                :class="cn('min-w-9 px-2', end(index) && 'sm:px-3')"
                disabled
            >
                <ChevronLeft v-if="end(index) === 'previous'" />
                <span v-if="end(index)" class="sr-only sm:not-sr-only">
                    {{ endLabel(link.label) }}
                </span>
                <span v-else v-html="link.label" />
                <ChevronRight v-if="end(index) === 'next'" />
            </Button>
        </template>
    </nav>
</template>
