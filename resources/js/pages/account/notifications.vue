<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import EmptyState from '@/components/shop/empty-state.vue';
import PagePagination from '@/components/shop/page-pagination.vue';
import { Button } from '@/components/ui/button';
import {
    formatNotificationDateTime,
    formatNotificationTime,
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
                class="text-sm text-muted-foreground tabular-nums"
            >
                {{ unreadCount }} belum dibaca
            </p>
            <span v-else />
            <Button
                type="button"
                variant="link"
                :disabled="markingAll"
                class="px-0"
                @click="markAllRead"
            >
                Tandai semua dibaca
            </Button>
        </div>

        <div class="flex flex-col gap-6">
            <section v-for="section in sections" :key="section.title">
                <h2 class="mb-2 text-sm font-medium text-muted-foreground">
                    {{ section.title }}
                </h2>
                <ul
                    class="divide-y divide-border overflow-hidden rounded-lg border border-border bg-card"
                >
                    <li v-for="item in section.items" :key="item.id">
                        <button
                            type="button"
                            class="flex w-full cursor-pointer items-start gap-3 px-4 py-3 text-left transition-colors hover:bg-muted/60 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none focus-visible:ring-inset"
                            @click="markRead(item)"
                        >
                            <span
                                :class="
                                    cn(
                                        'mt-1.5 size-2 shrink-0 rounded-full',
                                        item.read_at
                                            ? 'invisible'
                                            : 'bg-primary',
                                    )
                                "
                                aria-hidden="true"
                            />
                            <span class="block min-w-0 flex-1">
                                <span
                                    class="flex items-baseline justify-between gap-3"
                                >
                                    <span
                                        :class="
                                            cn(
                                                'text-sm text-foreground',
                                                !item.read_at && 'font-medium',
                                            )
                                        "
                                    >
                                        <span
                                            v-if="!item.read_at"
                                            class="sr-only"
                                        >
                                            Belum dibaca:
                                        </span>
                                        {{ item.title }}
                                    </span>
                                    <time
                                        v-if="item.created_at"
                                        class="shrink-0 text-xs text-muted-foreground tabular-nums"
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
                                </span>

                                <span
                                    v-if="item.body"
                                    class="mt-1 block text-sm text-muted-foreground"
                                >
                                    {{ item.body }}
                                </span>
                            </span>
                        </button>
                    </li>
                </ul>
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
