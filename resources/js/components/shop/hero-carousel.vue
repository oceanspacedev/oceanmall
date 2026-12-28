<script setup lang="ts">
import { nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import CollectionBanner from '@/components/shop/collection-banner.vue';
import type { Collection } from '@/types/shop';

const props = defineProps<{
    collections: Collection[];
}>();

const track = ref<HTMLElement | null>(null);
const activeIndex = ref(0);

function updateActiveIndex(): void {
    const el = track.value;

    if (!el || !props.collections.length) {
        return;
    }

    const children = Array.from(el.children) as HTMLElement[];

    if (!children.length) {
        return;
    }

    const center = el.scrollLeft + el.clientWidth / 2;
    let best = 0;
    let bestDist = Number.POSITIVE_INFINITY;

    children.forEach((child, index) => {
        const mid = child.offsetLeft + child.offsetWidth / 2;
        const dist = Math.abs(mid - center);

        if (dist < bestDist) {
            bestDist = dist;
            best = index;
        }
    });

    activeIndex.value = best;
}

function scrollToIndex(index: number): void {
    const el = track.value;
    const child = el?.children[index] as HTMLElement | undefined;

    if (!el || !child) {
        return;
    }

    el.scrollTo({
        left: child.offsetLeft - parseFloat(getComputedStyle(el).paddingLeft),
        behavior: 'smooth',
    });
}

onMounted(() => {
    nextTick(updateActiveIndex);
    track.value?.addEventListener('scroll', updateActiveIndex, {
        passive: true,
    });
    window.addEventListener('resize', updateActiveIndex);
});

onBeforeUnmount(() => {
    track.value?.removeEventListener('scroll', updateActiveIndex);
    window.removeEventListener('resize', updateActiveIndex);
});

watch(
    () => props.collections.length,
    () => nextTick(updateActiveIndex),
);
</script>

<template>
    <section v-if="collections.length">
        <div
            ref="track"
            class="relative flex snap-x snap-mandatory scroll-px-4 [scrollbar-width:none] gap-3 overflow-x-auto px-4 sm:scroll-px-6 sm:gap-4 sm:px-6 lg:mx-auto lg:max-w-7xl [&::-webkit-scrollbar]:hidden"
        >
            <div
                v-for="collection in collections"
                :key="collection.id"
                class="w-[calc(100vw-3rem)] shrink-0 snap-start sm:w-[min(100%,36rem)] lg:w-[min(100%,42rem)]"
            >
                <CollectionBanner :collection="collection" />
            </div>
        </div>

        <div
            v-if="collections.length > 1"
            class="mt-3 flex justify-center gap-2"
            role="tablist"
            aria-label="Slide promo"
        >
            <button
                v-for="(collection, index) in collections"
                :key="collection.id"
                type="button"
                role="tab"
                :aria-selected="index === activeIndex"
                :aria-label="`Slide ${index + 1}: ${collection.name}`"
                class="h-2 rounded-full transition-colors"
                :class="
                    index === activeIndex
                        ? 'w-5 bg-primary'
                        : 'w-2 bg-border hover:bg-muted-foreground'
                "
                @click="scrollToIndex(index)"
            />
        </div>
    </section>
</template>
