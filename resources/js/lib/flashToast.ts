import { router } from '@inertiajs/vue3';
import { toast } from 'vue-sonner';
import type { FlashToast } from '@/types/ui';

export function initializeFlashToast(): void {
    router.on('flash', (event) => {
        const flash = (event as CustomEvent).detail?.flash;
        const data = flash?.toast as FlashToast | undefined;

        if (!data) {
            return;
        }

        toast[data.type](data.message);
    });

    // A button pressed without a connection did nothing at all. Inertia sends other errors here as
    // well (a page's own code failing): those go on to Sentry.
    router.on('networkError', (event) => {
        if (event.detail.error.name !== 'HttpNetworkError') {
            return;
        }

        // One id: a page that asks again every few seconds shows it once.
        toast.error(
            'Koneksi terputus. Periksa jaringan internetmu, lalu coba lagi.',
            { id: 'network-error' },
        );

        return false;
    });
}
