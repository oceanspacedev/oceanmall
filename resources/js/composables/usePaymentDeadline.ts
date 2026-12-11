import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import type { ComputedRef } from 'vue';
import { computeCountdown, nextPollDelay } from '@/lib/payment-deadline';
import type { PaymentCountdown } from '@/lib/payment-deadline';

/**
 * Time left until a payment deadline (epoch ms), ticking once a second; null without a deadline.
 * Every tick reads the clock, and the tab coming back into view ticks at once.
 */
export function usePaymentCountdown(
    deadline: () => number | null,
): ComputedRef<PaymentCountdown | null> {
    const now = ref(Date.now());
    let timer: ReturnType<typeof setInterval> | null = null;

    const stop = () => {
        if (timer) {
            clearInterval(timer);
            timer = null;
        }
    };
    const tick = () => {
        now.value = Date.now();
        const end = deadline();

        if (end === null || now.value >= end) {
            stop();
        }
    };
    const start = () => {
        stop();
        tick();
        const end = deadline();

        if (end !== null && now.value < end) {
            timer = setInterval(tick, 1000);
        }
    };
    const onVisible = () => {
        if (!document.hidden) {
            start();
        }
    };

    onMounted(() => {
        start();
        document.addEventListener('visibilitychange', onVisible);
    });
    watch(deadline, start);
    onBeforeUnmount(() => {
        stop();
        document.removeEventListener('visibilitychange', onVisible);
    });

    return computed(() => {
        const end = deadline();

        return end === null ? null : computeCountdown(end, now.value);
    });
}

/**
 * Runs `check` while `active()`, backing off from every 15 s to once a minute, until the deadline
 * (one last check just after it). Nothing runs while the tab is hidden; coming back checks once,
 * since the customer usually paid in another app. A new deadline (fresh payment) starts over.
 */
export function usePaymentStatusPolling(
    check: () => void,
    active: () => boolean,
    deadline: () => number | null,
): void {
    let attempt = 0;
    let lastCheck = 0;
    let timer: ReturnType<typeof setTimeout> | null = null;

    const stop = () => {
        if (timer) {
            clearTimeout(timer);
            timer = null;
        }
    };
    const run = () => {
        lastCheck = Date.now();
        check();
    };
    const schedule = () => {
        stop();

        if (!active() || document.hidden) {
            return;
        }

        const delay = nextPollDelay(attempt, deadline(), Date.now());

        if (delay === null) {
            return;
        }

        timer = setTimeout(() => {
            timer = null;
            attempt += 1;
            run();
            schedule();
        }, delay);
    };
    const onVisibility = () => {
        if (document.hidden) {
            stop();

            return;
        }

        const end = deadline();

        if (
            active() &&
            (end === null || Date.now() < end) &&
            Date.now() - lastCheck > 10_000
        ) {
            run();
        }

        schedule();
    };

    onMounted(() => {
        schedule();
        document.addEventListener('visibilitychange', onVisibility);
    });
    watch(active, schedule);
    watch(deadline, () => {
        attempt = 0;
        schedule();
    });
    onBeforeUnmount(() => {
        stop();
        document.removeEventListener('visibilitychange', onVisibility);
    });
}
