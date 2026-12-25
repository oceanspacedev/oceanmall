import type { App } from 'vue';
import type { capture } from '@/lib/error-reports-client';

/** Written by app.blade.php when the server has a Sentry DSN. */
export type ReportSettings = {
    dsn: string;
    environment: string;
    release: string | null;
};

type Capture = typeof capture;

/**
 * Reports errors in the storefront to Sentry. The SDK is a chunk of its own, loaded once the page
 * works: a buyer on a slow phone does not wait for it, and errors before it arrives are kept.
 *
 * Call it before Inertia starts, which loads the first page before it makes the app: that page failing
 * to load is an error too. The answer watches the app's components.
 */
export function startErrorReports(): ((app: App) => void) | undefined {
    const settings = document.querySelector<HTMLMetaElement>(
        'meta[name="error-reports"]',
    )?.content;

    if (!settings) {
        return;
    }

    const early: Parameters<Capture>[] = [];
    let send: Capture = (...report) => {
        if (early.length < 10) {
            early.push(report);
        }
    };

    const onError = (event: ErrorEvent) => send(event.error ?? event.message);
    const onRejection = (event: PromiseRejectionEvent) => send(event.reason);

    window.addEventListener('error', onError);
    window.addEventListener('unhandledrejection', onRejection);

    const load = () =>
        import('@/lib/error-reports-client')
            .then((client) => {
                client.start(JSON.parse(settings) as ReportSettings);
                send = client.capture;
            })
            // Offline, or a chunk of an older release: the shop goes on without reports.
            .catch(() => {
                send = () => undefined;
            })
            // From here on the SDK listens to the window itself.
            .finally(() => {
                window.removeEventListener('error', onError);
                window.removeEventListener('unhandledrejection', onRejection);
                early.splice(0).forEach((report) => send(...report));
            });

    if (document.readyState === 'complete') {
        void load();
    } else {
        window.addEventListener('load', () => void load(), { once: true });
    }

    return (app) => {
        // Vue keeps an error in a component away from the window and only prints it.
        app.config.errorHandler = (error, component) => {
            console.error(error);
            send(error, component?.$options.__name);
        };
    };
}
