<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { CheckCheck, ChevronRight } from 'lucide-vue-next';
import { computed, ref } from 'vue';
import EmptyState from '@/components/shop/empty-state.vue';
import PagePagination from '@/components/shop/page-pagination.vue';
import { Button } from '@/components/ui/button';
import {
    formatNotificationDateTime,
    formatNotificationTime,
    getNotificationVisual,
    groupNotificationsByDay,
} from '@/lib/notifications';
import type { NotificationItem } from '@/lib/notifications';
import { cn } from '@/lib/utils';
import accountNotifications from '@/routes/account/notifications';
import * as shop from '@/routes/shop';

type Paginated<T> = {
    data: T[];
    total: number;
    current_page: number;
    last_page: number;
    links: Array<{ url: string | null; label: string; active: boolean }>;
};

const props = defineProps<{
    notifications: Paginated<NotificationItem>;
}>();

const page = usePage();

const unreadCount = computed(() =>
    Number(page.props.notificationsUnreadCount ?? 0),
);

const hasUnread = computed(
    () =>
        props.notifications.data.some((item) => !item.read_at) ||
        unreadCount.value > 0,
);

const sections = computed(() =>
    groupNotificationsByDay(props.notifications.data),
);

const markingAll = ref(false);

function hasTarget(item: NotificationItem): boolean {
    return Boolean(item.url) && item.url !== '#';
}

function markRead(item: NotificationItem): void {
    const navigate = () => {
        if (hasTarget(item)) {
            router.visit(item.url);
        }
    };

    if (!item.read_at) {
        router.post(
            accountNotifications.read.url(item.id),
            {},
            { preserveScroll: true, onFinish: navigate },
        );

        return;
    }

    navigate();
}

function markAllRead(): void {
    if (markingAll.value) {
        return;
    }

    markingAll.value = true;
    router.post(
        accountNotifications.readAll.url(),
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                markingAll.value = false;
            },
        },
    );
}
</script>

<template>
    <Head title="Notifikasi" />

    <EmptyState
        v-if="notifications.data.length === 0"
        title="Belum ada notifikasi"
        description="Info pembayaran dan pengiriman pesananmu akan muncul di sini."
        illustration="notifications-empty"
    >
        <template #action>
            <Button as-child size="xl">
                <Link :href="shop.index.url()"> Belanja sekarang </Link>
            </Button>
        </template>
    </EmptyState>

    <template v-else>
        <div
            v-if="hasUnread"
            class="mb-4 flex items-center justify-between gap-3"
        >
            <p
                v-if="unreadCount > 0"
                class="text-xs font-medium text-muted-foreground tabular-nums"
            >
                {{ unreadCount }} belum dibaca
            </p>
            <span v-else />
            <Button
                type="button"
                variant="ghost"
                size="sm"
                :disabled="markingAll"
                class="h-auto gap-1.5 px-2 py-1 text-xs font-semibold text-primary hover:bg-accent hover:text-[var(--om-navy-hover)]"
                @click="markAllRead"
            >
                <CheckCheck class="size-3.5" aria-hidden="true" />
                Tandai semua dibaca
            </Button>
        </div>

        <div class="space-y-5">
            <section v-for="section in sections" :key="section.title">
                <h2 class="mb-2 text-[13px] font-medium text-muted-foreground">
                    {{ section.title }}
                </h2>
                <div
                    class="overflow-hidden rounded-lg border border-border bg-card"
                >
                    <ul class="divide-y divide-border">
                        <li v-for="item in section.items" :key="item.id">
                            <button
                                type="button"
                                :class="
                                    cn(
                                        'group flex w-full cursor-pointer items-start gap-3.5 px-4 py-3.5 text-left transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none focus-visible:ring-inset',
                                        item.read_at
                                            ? 'bg-card hover:bg-muted/60'
                                            : 'bg-accent/45 hover:bg-accent/75',
                                    )
                                "
                                @click="markRead(item)"
                            >
                                <span
                                    :class="
                                        cn(
                                            'mt-0.5 flex size-10 shrink-0 items-center justify-center rounded-full ring-1 ring-inset',
                                            getNotificationVisual(item.type)
                                                .badgeClass,
                                        )
                                    "
                                    aria-hidden="true"
                                >
                                    <component
                                        :is="
                                            getNotificationVisual(item.type)
                                                .icon
                                        "
                                        class="size-[18px]"
                                        :stroke-width="1.75"
                                    />
                                </span>

                                <span class="block min-w-0 flex-1">
                                    <span
                                        class="flex items-start justify-between gap-3"
                                    >
                                        <span
                                            :class="
                                                cn(
                                                    'text-[14px] leading-5 text-foreground',
                                                    item.read_at
                                                        ? 'font-medium'
                                                        : 'font-semibold',
                                                )
                                            "
                                        >
                                            {{ item.title }}
                                        </span>
                                        <span
                                            class="flex shrink-0 items-center gap-2 pt-0.5"
                                        >
                                            <time
                                                v-if="item.created_at"
                                                class="text-xs text-foreground/65 tabular-nums"
                                                :datetime="item.created_at"
                                                :title="
                                                    formatNotificationDateTime(
                                                        item.created_at,
                                                    )
                                                "
                                            >
                                                {{
                                                    formatNotificationTime(
                                                        item.created_at,
                                                    )
                                                }}
                                            </time>
                                            <template v-if="!item.read_at">
                                                <span
                                                    class="size-2 shrink-0 rounded-full bg-[var(--om-sale)]"
                                                    aria-hidden="true"
                                                />
                                                <span class="sr-only">
                                                    Belum dibaca
                                                </span>
                                            </template>
                                        </span>
                                    </span>

                                    <span
                                        v-if="item.body"
                                        class="mt-1 block text-[13px] leading-relaxed text-foreground/75"
                                    >
                                        {{ item.body }}
                                    </span>

                                    <span
                                        v-if="item.order_number"
                                        class="mt-1.5 inline-flex items-center gap-1 text-xs font-medium text-foreground/65 tabular-nums transition-colors group-hover:text-primary"
                                    >
                                        <span>{{ item.order_number }}</span>
                                        <ChevronRight
                                            v-if="hasTarget(item)"
                                            class="size-3.5 transition-transform group-hover:translate-x-0.5"
                                            aria-hidden="true"
                                        />
                                    </span>
                                </span>
                            </button>
                        </li>
                    </ul>
                </div>
            </section>
        </div>

        <PagePagination
            v-if="notifications.last_page > 1"
            class="mt-6"
            :links="notifications.links"
            :current-page="notifications.current_page"
            :last-page="notifications.last_page"
        />
    </template>
</template>
