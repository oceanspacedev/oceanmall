import type { PaymentAction } from '@/types/shop';

// Same rules as the app (mobile/lib/format.ts parseApiDate, mobile/lib/countdown.ts).
const ZONELESS = /^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2}(\.\d+)?)?$/;

/** The countdown turns red below this. */
const URGENT_BELOW_MS = 60 * 60 * 1000;

/** Status checks start every 15 s and slow down to once a minute (sync-payment allows 12 a minute). */
const POLL_DELAYS_MS = [15_000, 20_000, 30_000, 45_000, 60_000];

/** Without a deadline (a VA without expiry_date) checks stop after this many, about 20 minutes. */
const MAX_UNDATED_POLLS = 20;

export type PaymentCountdown = {
    /** 'HH:MM:SS' */
    text: string;
    /** Minute precision, for screen readers. */
    spoken: string;
    expired: boolean;
    /** Under an hour left (never true once expired). */
    urgent: boolean;
};

/** Epoch ms of a provider deadline. A time without a zone is WIB, as the gateways send it. */
export function parsePaymentDeadline(value: unknown): number | null {
    if (typeof value !== 'string' || value.trim() === '') {
        return null;
    }

    let text = value.trim();

    if (ZONELESS.test(text)) {
        text = text.replace(' ', 'T');

        if (/T\d{2}:\d{2}$/.test(text)) {
            text += ':00';
        }

        text += '+07:00';
    }

    const ms = Date.parse(text);

    return Number.isNaN(ms) ? null : ms;
}

/** Deadline of a pending online payment, if the provider gave one. */
export function paymentActionDeadline(
    action: PaymentAction | null | undefined,
): number | null {
    if (!action || action.kind === 'none') {
        return null;
    }

    return parsePaymentDeadline(
        action.data.expiry_date ?? action.data.expires_at,
    );
}

function pad2(value: number): string {
    return value < 10 ? `0${value}` : String(value);
}

export function computeCountdown(
    endMs: number,
    nowMs: number,
): PaymentCountdown {
    const remainingMs = Math.max(0, endMs - nowMs);
    const expired = remainingMs <= 0;
    const totalSeconds = Math.ceil(remainingMs / 1000);
    const hours = Math.floor(totalSeconds / 3600);
    const minutes = Math.floor((totalSeconds % 3600) / 60);
    const seconds = totalSeconds % 60;

    let spoken: string;

    if (expired) {
        spoken = 'waktu habis';
    } else if (hours > 0) {
        spoken = `${hours} jam ${minutes} menit`;
    } else if (minutes > 0) {
        spoken = `${minutes} menit`;
    } else {
        spoken = 'kurang dari 1 menit';
    }

    return {
        text: `${pad2(hours)}:${pad2(minutes)}:${pad2(seconds)}`,
        spoken,
        expired,
        urgent: !expired && remainingMs < URGENT_BELOW_MS,
    };
}

/** '12 Des 2026, 10.00 WIB' */
export function formatPaymentDeadline(endMs: number): string {
    const text = new Date(endMs).toLocaleString('id-ID', {
        timeZone: 'Asia/Jakarta',
        day: 'numeric',
        month: 'short',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    });

    return `${text} WIB`;
}

/**
 * Wait before the next status check, or null once the deadline has passed (or, without a deadline,
 * after MAX_UNDATED_POLLS checks). The wait never runs past the deadline by more than a moment, so
 * a payment made in the last seconds is still seen.
 */
export function nextPollDelay(
    attempt: number,
    deadlineMs: number | null,
    nowMs: number,
): number | null {
    const delay = POLL_DELAYS_MS[Math.min(attempt, POLL_DELAYS_MS.length - 1)];

    if (deadlineMs === null) {
        return attempt < MAX_UNDATED_POLLS ? delay : null;
    }

    const remaining = deadlineMs - nowMs;

    return remaining <= 0 ? null : Math.min(delay, remaining + 1500);
}

export function expiredPaymentMessage(
    canRetry: boolean,
    variant: 'panel' | 'placed' = 'panel',
): string {
    if (!canRetry) {
        return 'Batas pembayaran sudah lewat. Pembayaran ulang tidak tersedia untuk pesanan ini.';
    }

    return variant === 'placed'
        ? 'Batas pembayaran sudah lewat. Buka pesananmu untuk membuat pembayaran baru.'
        : 'Batas pembayaran sudah lewat. Buat pembayaran baru untuk melanjutkan.';
}
