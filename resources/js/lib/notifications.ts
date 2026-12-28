import {
    Bell,
    CircleCheckBig,
    FileX,
    HandCoins,
    PackageCheck,
    PackageOpen,
    ShoppingBag,
    Truck,
    Undo2,
    Wallet,
    XCircle,
} from 'lucide-vue-next';
import type { Component } from 'vue';

/**
 * Customer notifications, shared by the account page. Mirrors the mobile app
 * (mobile/app/notifications.tsx, mobile/lib/format.ts): one icon and tone per
 * App\Enums\OrderNotificationType, grouped by calendar day in WIB.
 */

export type NotificationItem = {
    id: string;
    title: string;
    body: string;
    url: string;
    order_number: string | null;
    type: string | null;
    read_at: string | null;
    created_at: string | null;
};

export type NotificationGroupLabel =
    'Hari ini' | 'Kemarin' | 'Minggu ini' | 'Lebih lama';

export type NotificationSection = {
    title: NotificationGroupLabel;
    items: NotificationItem[];
};

export type NotificationVisual = {
    icon: Component;
    badgeClass: string;
};

const NAVY = 'bg-accent text-primary ring-primary/10';
const WARNING =
    'bg-[var(--om-warning-soft)] text-[var(--om-warning)] ring-[var(--om-warning)]/15';
const SUCCESS =
    'bg-[var(--om-success-soft)] text-[var(--om-success)] ring-[var(--om-success)]/15';
const SALE =
    'bg-[var(--om-sale-soft)] text-[var(--om-sale)] ring-[var(--om-sale)]/15';

const DEFAULT_VISUAL: NotificationVisual = { icon: Bell, badgeClass: NAVY };

const NOTIFICATION_VISUALS: Record<string, NotificationVisual> = {
    awaiting_payment: { icon: Wallet, badgeClass: WARNING },
    order_placed: { icon: ShoppingBag, badgeClass: NAVY },
    paid: { icon: CircleCheckBig, badgeClass: SUCCESS },
    shipped: { icon: Truck, badgeClass: NAVY },
    delivered: { icon: PackageCheck, badgeClass: SUCCESS },
    cancelled: { icon: XCircle, badgeClass: SALE },
    proof_rejected: { icon: FileX, badgeClass: WARNING },
    return_approved: { icon: Undo2, badgeClass: SUCCESS },
    return_rejected: { icon: XCircle, badgeClass: SALE },
    return_received: { icon: PackageOpen, badgeClass: NAVY },
    refunded: { icon: HandCoins, badgeClass: SUCCESS },
    payment_under_review: { icon: Wallet, badgeClass: WARNING },
};

export function getNotificationVisual(
    type?: string | null,
): NotificationVisual {
    return (type && NOTIFICATION_VISUALS[type]) || DEFAULT_VISUAL;
}

const MONTHS = [
    'Jan',
    'Feb',
    'Mar',
    'Apr',
    'Mei',
    'Jun',
    'Jul',
    'Agu',
    'Sep',
    'Okt',
    'Nov',
    'Des',
];

/** WIB is UTC+7 all year (Indonesia has no daylight saving). */
const WIB_OFFSET_MS = 7 * 60 * 60 * 1000;
const DAY_MS = 24 * 60 * 60 * 1000;

/** A date-time with no zone ("2026-10-14 09:37:00"), which the backend means as WIB. */
const ZONELESS = /^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2}(\.\d+)?)?$/;

export function parseNotificationDate(value?: string | null): Date | null {
    if (!value) {
        return null;
    }

    let text = value.trim();
    text = text.replace(
        /\.(\d+)/,
        (_, fraction: string) => `.${`${fraction}000`.slice(0, 3)}`,
    );

    if (ZONELESS.test(text)) {
        text = text.replace(' ', 'T');

        if (/T\d{2}:\d{2}$/.test(text)) {
            text += ':00';
        }

        text += '+07:00';
    }

    const date = new Date(text);

    return Number.isNaN(date.getTime()) ? null : date;
}

type WibParts = {
    year: number;
    month: number;
    day: number;
    hour: number;
    minute: number;
};

function wibParts(date: Date): WibParts {
    const wib = new Date(date.getTime() + WIB_OFFSET_MS);

    return {
        year: wib.getUTCFullYear(),
        month: wib.getUTCMonth(),
        day: wib.getUTCDate(),
        hour: wib.getUTCHours(),
        minute: wib.getUTCMinutes(),
    };
}

function pad2(value: number): string {
    return value < 10 ? `0${value}` : String(value);
}

function clock(parts: WibParts): string {
    return `${pad2(parts.hour)}:${pad2(parts.minute)}`;
}

/** Calendar day in WIB as a whole number, so "today" follows Jakarta's midnight. */
function wibDay(ms: number): number {
    return Math.floor((ms + WIB_OFFSET_MS) / DAY_MS);
}

const GROUP_ORDER: NotificationGroupLabel[] = [
    'Hari ini',
    'Kemarin',
    'Minggu ini',
    'Lebih lama',
];

function groupOf(value: string | null, today: number): NotificationGroupLabel {
    const date = parseNotificationDate(value);

    if (!date) {
        return 'Lebih lama';
    }

    const age = today - wibDay(date.getTime());

    if (age <= 0) {
        return 'Hari ini';
    }

    if (age === 1) {
        return 'Kemarin';
    }

    return age <= 6 ? 'Minggu ini' : 'Lebih lama';
}

/** Groups keep the order the server sent (newest first) inside each day bucket. */
export function groupNotificationsByDay(
    items: NotificationItem[],
    now: number = Date.now(),
): NotificationSection[] {
    const today = wibDay(now);
    const buckets = new Map<NotificationGroupLabel, NotificationItem[]>();

    for (const item of items) {
        const label = groupOf(item.created_at, today);
        buckets.set(label, [...(buckets.get(label) ?? []), item]);
    }

    return GROUP_ORDER.filter((label) => buckets.has(label)).map((label) => ({
        title: label,
        items: buckets.get(label) ?? [],
    }));
}

/** "Baru saja", "5 mnt lalu", "3 jam lalu", "Kemarin, 09:37", "14 Okt, 09:37", "14 Okt 2025". */
export function formatNotificationTime(
    value?: string | null,
    now: number = Date.now(),
): string {
    const date = parseNotificationDate(value);

    if (!date) {
        return '';
    }

    const elapsedSeconds = Math.floor((now - date.getTime()) / 1000);

    if (elapsedSeconds < 60) {
        return 'Baru saja';
    }

    if (elapsedSeconds < 3600) {
        return `${Math.floor(elapsedSeconds / 60)} mnt lalu`;
    }

    if (elapsedSeconds < 86400) {
        return `${Math.floor(elapsedSeconds / 3600)} jam lalu`;
    }

    const then = wibParts(date);
    const current = wibParts(new Date(now));
    const dayIndex = (parts: WibParts) =>
        Date.UTC(parts.year, parts.month, parts.day) / DAY_MS;

    if (dayIndex(current) - dayIndex(then) === 1) {
        return `Kemarin, ${clock(then)}`;
    }

    if (then.year === current.year) {
        return `${then.day} ${MONTHS[then.month]}, ${clock(then)}`;
    }

    return `${then.day} ${MONTHS[then.month]} ${then.year}`;
}

/** "14 Okt 2026, 09:37 WIB", for the tooltip of a relative time. */
export function formatNotificationDateTime(value?: string | null): string {
    const date = parseNotificationDate(value);

    if (!date) {
        return '';
    }

    const parts = wibParts(date);

    return `${parts.day} ${MONTHS[parts.month]} ${parts.year}, ${clock(parts)} WIB`;
}
