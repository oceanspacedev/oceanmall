import {
    breadcrumbsIntegration,
    captureException,
    dedupeIntegration,
    eventFiltersIntegration,
    globalHandlersIntegration,
    init,
    linkedErrorsIntegration,
} from '@sentry/browser';
import type { Breadcrumb, ErrorEvent } from '@sentry/browser';
import { cleanText, cleanUrl } from '@/lib/error-privacy';
import type { ReportSettings } from '@/lib/error-reports';

export function start({ dsn, environment, release }: ReportSettings): void {
    init({
        dsn,
        environment,
        release: release ?? undefined,
        // Listed one by one: the defaults also report every visit and the labels a buyer clicks, and
        // wrap setTimeout, which loses a rejected promise when a timer fails in the same moment.
        defaultIntegrations: false,
        integrations: [
            eventFiltersIntegration(),
            globalHandlersIntegration(),
            linkedErrorsIntegration(),
            dedupeIntegration(),
            breadcrumbsIntegration({ dom: false }),
        ],
        dataCollection: {
            userInfo: false,
            cookies: false,
            httpHeaders: false,
            httpBodies: [],
            urlQueryParams: false,
            stackFrameVariables: false,
        },
        // A buyer's connection dropped, or a browser extension failed: not ours to fix.
        ignoreErrors: [
            /^(TypeError: )?(Failed to fetch|Load failed|NetworkError when attempting to fetch resource\.?|Network Error)$/,
        ],
        denyUrls: [/^[\w-]*extension:\/\//],
        beforeSend: clean,
    });
}

/** An error nothing in the page dealt with; `component` when it came from a Vue component. */
export function capture(error: unknown, component?: string): void {
    captureException(error, {
        captureContext: { tags: { component } },
        mechanism: { type: 'generic', handled: false },
    });
}

/** Keeps what is listed here; see App\Support\ErrorReport for the server's reports. */
function clean(event: ErrorEvent): ErrorEvent {
    for (const exception of event.exception?.values ?? []) {
        exception.value = exception.value && cleanText(exception.value);
    }

    return {
        type: undefined,
        event_id: event.event_id,
        timestamp: event.timestamp,
        platform: event.platform,
        level: event.level,
        environment: event.environment,
        release: event.release,
        sdk: event.sdk,
        debug_meta: event.debug_meta,
        tags: event.tags,
        exception: event.exception,
        message: event.message && cleanText(event.message),
        request: {
            url: cleanUrl(window.location.href),
            headers: { 'User-Agent': navigator.userAgent },
        },
        breadcrumbs: event.breadcrumbs?.map(cleanBreadcrumb),
    };
}

function cleanBreadcrumb(crumb: Breadcrumb): Breadcrumb {
    const { url, from, to, method, status_code } = crumb.data ?? {};
    const path = (value: unknown) =>
        typeof value === 'string' ? cleanUrl(value) : undefined;

    return {
        timestamp: crumb.timestamp,
        type: crumb.type,
        category: crumb.category,
        level: crumb.level,
        data: {
            url: path(url),
            from: path(from),
            to: path(to),
            method,
            status_code,
        },
    };
}
