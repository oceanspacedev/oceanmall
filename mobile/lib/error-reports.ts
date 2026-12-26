import type {
  Breadcrumb,
  ErrorEvent,
  Exception,
  ReactNativeOptions,
  StackFrame,
} from '@sentry/react-native';
import { Platform } from 'react-native';
import { API_URL, SENTRY_DSN } from '@/lib/config';
import { cleanText, cleanUrl } from '@/lib/error-privacy';

type SDK = typeof import('@sentry/react-native');
type EventHint = Parameters<NonNullable<ReactNativeOptions['beforeSend']>>[1];
type Integration = Parameters<SDK['addIntegration']>[0];
type DebugImage = NonNullable<NonNullable<ErrorEvent['debug_meta']>['images']>[number];

/** No connection or a slow server (lib/network.tsx): nothing for us to fix. */
const NOT_REPORTED = ['NetworkError', 'TimeoutError'];

let sdk: SDK | undefined;

/**
 * Reports errors and crashes of a release build to Sentry, project oceanmall-mobile, by the rules of the
 * web shop (resources/js/lib/error-reports-client.ts): nothing without EXPO_PUBLIC_SENTRY_DSN, and a
 * JavaScript report is written anew by cleanEvent(). A native crash report does not pass through it;
 * the native options below keep it down to the crash and the device (mobile/README.md).
 *
 * It starts when this module loads, first in app/_layout.tsx, so an app that fails while its other
 * modules load is reported too. It imports nothing of the app for the same reason, and loads the SDK only
 * for a build that reports, inside the try: a failing SDK never keeps the app from opening.
 */
function start(): void {
  if (__DEV__ || !SENTRY_DSN || (Platform.OS !== 'ios' && Platform.OS !== 'android')) {
    return;
  }

  try {
    const Sentry: SDK = require('@sentry/react-native');
    Sentry.init({
      dsn: SENTRY_DSN,
      environment: /^https:\/\/[^/]*staging/i.test(API_URL) ? 'staging' : 'production',
      // Listed one by one: the defaults also add Expo and device details, the list of modules, and
      // tracing, sessions, replay, screenshots and taps once their options are set.
      defaultIntegrations: false,
      integrations: [
        sdkFailures,
        Sentry.reactNativeErrorHandlersIntegration(),
        Sentry.nativeLinkedErrorsIntegration(),
        Sentry.inboundFiltersIntegration(),
        Sentry.dedupeIntegration(),
        Sentry.breadcrumbsIntegration(),
        Sentry.nativeReleaseIntegration(),
        Sentry.sdkInfoIntegration(),
        Sentry.deviceContextIntegration(),
        Sentry.createReactNativeRewriteFrames(),
        Sentry.debugMetaIntegration(),
      ],
      sendDefaultPii: false,
      enableAutoSessionTracking: false,
      enableAutoPerformanceTracing: false,
      enableAppStartTracking: false,
      enableNativeFramesTracking: false,
      enableStallTracking: false,
      enableUserInteractionTracing: false,
      enableCaptureFailedRequests: false,
      enableLogs: false,
      attachScreenshot: false,
      attachViewHierarchy: false,
      // What the native SDKs would add to a crash on their own: memory around the crash (iOS), and
      // breadcrumbs of screens, taps, requests with their query, and system events.
      enableMemoryIntrospection: false,
      enableAutoBreadcrumbTracking: false,
      enableNetworkBreadcrumbs: false,
      enableActivityLifecycleBreadcrumbs: false,
      enableAppLifecycleBreadcrumbs: false,
      enableSystemEventBreadcrumbs: false,
      enableAppComponentBreadcrumbs: false,
      enableUserInteractionBreadcrumbs: false,
      enableNetworkEventBreadcrumbs: false,
      // Runs before a breadcrumb is kept and handed to the native SDKs, which add it to a crash.
      beforeBreadcrumb: cleanBreadcrumb,
      beforeSend: cleanEvent,
    });
    sdk = Sentry;
  } catch {
    // The app runs as before, without reports.
  }
}

/** An error the root error screen shows: React keeps it from the global handler. */
export function reportError(error: unknown): void {
  try {
    sdk?.captureException(error, { mechanism: { type: 'generic', handled: false } });
  } catch {
    // A failed report never takes the screen down with it.
  }
}

/**
 * When the SDK fails while it prepares a report, it reports that failure itself: past beforeSend, with
 * all the scope holds. Only the kind of error leaves then. Nothing here may fail, or the SDK reports
 * that failure the same way, without end.
 */
export const sdkFailures: Integration = {
  name: 'SdkFailures',
  setup: (client) => {
    client.on('beforeSendEvent', (event, hint) => {
      if (!(hint?.data as { __sentry__?: boolean } | undefined)?.__sentry__) {
        return;
      }

      const { event_id, timestamp, platform, environment, release, dist, sdk } = event;
      const type = event.exception?.values?.[0]?.type;
      for (const key of Object.keys(event)) {
        delete event[key as keyof typeof event];
      }
      Object.assign(event, {
        event_id,
        timestamp,
        platform,
        environment,
        release,
        dist,
        sdk,
        level: 'error',
        exception: { values: [{ type, mechanism: { type: 'internal', handled: false } }] },
      });
    });
  },
};

/** Writes the report anew from what is listed here; see App\Support\ErrorReport for the server's. */
export function cleanEvent(event: ErrorEvent, hint: EventHint): ErrorEvent | null {
  const error = hint.originalException as
    { name?: unknown; status?: unknown; path?: unknown } | undefined;

  if (NOT_REPORTED.includes(String(error?.name))) {
    return null;
  }

  // An ApiError's message and body are the server's words, which can quote the buyer.
  const apiError =
    error?.name === 'ApiError'
      ? `HTTP ${String(error.status)} ${cleanUrl(String(error.path ?? ''))}`
      : undefined;
  const { os, device, app } = event.contexts ?? {};
  hint.attachments = [];

  return {
    type: undefined,
    event_id: event.event_id,
    timestamp: event.timestamp,
    platform: event.platform,
    level: event.level,
    environment: event.environment,
    release: event.release,
    dist: event.dist,
    sdk: event.sdk,
    exception: {
      values: event.exception?.values?.map((exception) =>
        cleanException(exception, exception.type === 'ApiError' ? apiError : undefined)
      ),
    },
    debug_meta: { images: event.debug_meta?.images?.flatMap(cleanImage) },
    message: event.message && cleanText(event.message),
    contexts: {
      os: { name: os?.name, version: os?.version },
      device: { model: device?.model },
      app: { app_version: app?.app_version },
    },
    breadcrumbs: event.breadcrumbs?.map(cleanBreadcrumb),
  };
}

/** `apiError` replaces an ApiError's value; an ApiError linked as the cause of another error has none. */
function cleanException(
  { type, value, mechanism, stacktrace }: Exception,
  apiError: string | undefined
): Exception {
  return {
    type: type && cleanText(type),
    value: type === 'ApiError' ? apiError : value && cleanText(value),
    mechanism: mechanism && { type: mechanism.type, handled: mechanism.handled },
    stacktrace: stacktrace && { frames: stacktrace.frames?.map(cleanFrame) },
  };
}

/** A JavaScript frame, or a native one of an error a native module returned. */
function cleanFrame(frame: StackFrame): StackFrame {
  return {
    filename: frame.filename && cleanUrl(frame.filename),
    module: frame.module,
    function: frame.function,
    lineno: frame.lineno,
    colno: frame.colno,
    in_app: frame.in_app,
    platform: frame.platform,
    instruction_addr: frame.instruction_addr,
  };
}

/** Which source map belongs to the bundle: Sentry finds it by its debug id. */
function cleanImage(image: DebugImage): DebugImage[] {
  return image.type === 'sourcemap'
    ? [{ type: image.type, code_file: cleanUrl(image.code_file), debug_id: image.debug_id }]
    : [];
}

export function cleanBreadcrumb(crumb: Breadcrumb): Breadcrumb {
  const { url, method, status_code } = crumb.data ?? {};

  return {
    timestamp: crumb.timestamp,
    type: crumb.type,
    category: crumb.category,
    level: crumb.level,
    data: {
      url: typeof url === 'string' ? cleanUrl(url) : undefined,
      method: typeof method === 'string' ? cleanText(method) : undefined,
      status_code: typeof status_code === 'number' ? status_code : undefined,
    },
  };
}

start();
