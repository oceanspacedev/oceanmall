import {
    breadcrumbsIntegration,
    captureException,
    dedupeIntegration,
    eventFiltersIntegration,
    globalHandlersIntegration,
    init,
    linkedErrorsIntegration,
} from '@sentry/browser';
import type {
    Breadcrumb,
    ErrorEvent,
    EventHint,
    Exception,
} from '@sentry/browser';
import { browserName, cleanText, cleanUrl } from '@/lib/error-privacy';
import type { ReportSettings } from '@/lib/error-reports';

type DebugImage = NonNullable<
    NonNullable<ErrorEvent['debug_meta']>['images']
>[number];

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

/** Writes the report anew from what is listed here; see App\Support\ErrorReport for the server's. */
function clean(event: ErrorEvent, hint: EventHint): ErrorEvent {
    hint.attachments = [];

    return {
        type: undefined,
        event_id: event.event_id,
        timestamp: event.timestamp,
        platform: event.platform,
        level: event.level,
        environment: event.environment,
        release: event.release,
        sdk: event.sdk,
        tags: { component: event.tags?.component },
        exception: { values: event.exception?.values?.map(cleanException) },
        debug_meta: { images: event.debug_meta?.images?.flatMap(cleanImage) },
        message: event.message && cleanText(event.message),
        request: {
            url: cleanUrl(window.location.href),
            headers: { 'User-Agent': browserName(navigator.userAgent) },
        },
        breadcrumbs: event.breadcrumbs?.map(cleanBreadcrumb),
    };
}

function cleanException({
    type,
    value,
    mechanism,
    stacktrace,
}: Exception): Exception {
    return {
        type: type && cleanText(type),
        value: value && cleanText(value),
        mechanism: mechanism && {
            type: mechanism.type,
            handled: mechanism.handled,
        },
        stacktrace: stacktrace && {
            // An error in the page itself has the page's address as its file.
            frames: stacktrace.frames?.map((frame) => ({
                filename: frame.filename && cleanUrl(frame.filename),
                function: frame.function,
                lineno: frame.lineno,
                colno: frame.colno,
                in_app: frame.in_app,
            })),
        },
    };
}

/** Which source map belongs to a file: Sentry finds it by the name the frames carry. */
function cleanImage(image: DebugImage): DebugImage[] {
    return image.type === 'sourcemap'
        ? [
              {
                  type: image.type,
                  code_file: cleanUrl(image.code_file),
                  debug_id: image.debug_id,
              },
          ]
        : [];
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
