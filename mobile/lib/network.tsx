import { Icon } from '@/components/ui/icon';
import { Text } from '@/components/ui/text';
import { ToastHost } from '@/components/ui/toast';
import { announce } from '@/lib/a11y';
import { API_URL } from '@/lib/config';
import { FONTS } from '@/lib/fonts';
import { COLORS } from '@/lib/theme';
import { CircleCheck, RefreshCw, WifiOff } from 'lucide-react-native';
import { useCallback, useEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import { ActivityIndicator, AppState, Pressable, StyleSheet, View } from 'react-native';
import { SafeAreaInsetsContext, useSafeAreaInsets } from 'react-native-safe-area-context';

export const OFFLINE_COPY = {
  /** Used by errorMessage() when a request failed because the device is offline. */
  message: 'Kamu sedang offline',
  /** Text of the in-flow strip under the status bar. */
  banner: 'Tidak ada koneksi internet',
  /** Second line of the strip: what the person can do about it. */
  hint: 'Periksa Wi-Fi atau data seluler',
  retry: 'Coba lagi',
  retrying: 'Memeriksa…',
  stillOffline: 'Masih belum tersambung',
  recovered: 'Kembali online',
};

/** The server is unreachable: the device is offline, or the connection dropped. */
export class NetworkError extends Error {
  constructor(message = OFFLINE_COPY.message) {
    super(message);
    this.name = 'NetworkError';
  }
}

/**
 * The server did not answer in time. Deliberately NOT a NetworkError: a slow
 * request on a working connection must not flip the app into its offline state.
 */
export class TimeoutError extends Error {
  constructor(message = 'Server lambat merespons. Coba lagi.') {
    super(message);
    this.name = 'TimeoutError';
  }
}

/** True when the failure means "no connection". A timeout is not one (checked first). */
export function isNetworkFailure(error: unknown): boolean {
  if (error instanceof TimeoutError) {
    return false;
  }
  if (error instanceof NetworkError) {
    return true;
  }
  const message = error instanceof Error ? error.message : String(error ?? '');
  return /network request failed|failed to fetch|load failed|network error|internet|offline|econnrefused|enotfound|socket/i.test(
    message
  );
}

/**
 * True when a fetch rejection means the request never reached the server. expo/fetch (the global
 * fetch since SDK 56) reports every native failure as "fetch failed: …"; React Native's own fetch
 * says "Network request failed"; browsers say "Failed to fetch", "Load failed" (Safari) or
 * "NetworkError when attempting to fetch resource." (Firefox). Anything else was thrown while the
 * request was being built (a body fetch cannot encode, a file it cannot read): not "offline".
 */
export function isTransportFailure(error: unknown): boolean {
  if (error instanceof NetworkError) {
    return true;
  }
  const message = error instanceof Error ? error.message : '';
  return /^fetch failed\b|network request failed|failed to fetch|load failed|networkerror/i.test(
    message
  );
}

type Listener = (online: boolean) => void;

let reachable = true;
const listeners = new Set<Listener>();

function setReachable(next: boolean): void {
  if (reachable === next) {
    return;
  }
  reachable = next;
  listeners.forEach((listener) => listener(reachable));
}

export function reportNetworkSuccess(): void {
  setReachable(true);
}

export function reportNetworkFailure(): void {
  setReachable(false);
}

export function subscribeNetwork(listener: Listener): () => void {
  listeners.add(listener);
  listener(reachable);
  return () => {
    listeners.delete(listener);
  };
}

function serverOrigin(): string {
  return API_URL.replace(/\/api\/v1\/?$/, '');
}

export async function fetchWithTimeout(
  url: string,
  init: RequestInit = {},
  timeoutMs = 8000
): Promise<Response> {
  const controller = new AbortController();
  let timer: ReturnType<typeof setTimeout> | undefined;
  const timeout = new Promise<never>((_, reject) => {
    timer = setTimeout(() => {
      controller.abort();
      reject(new TimeoutError());
    }, timeoutMs);
  });

  try {
    const request = fetch(url, { ...init, signal: controller.signal });
    request.catch(() => {
      // Swallow abort/errors after the timeout already won the race.
    });
    return await Promise.race([request, timeout]);
  } finally {
    if (timer) {
      clearTimeout(timer);
    }
  }
}

/**
 * What one ping of the server's /up endpoint can say:
 * - 'up': it answered.
 * - 'down': the connection failed outright (no route, refused, dropped).
 * - 'slow': it did not answer within the time limit. Proves nothing: like a request TimeoutError,
 *   a slow answer on a weak connection is not "offline".
 */
type ProbeResult = 'up' | 'down' | 'slow';

/**
 * Pings /up once. Never rejects. With no server configured (a release build without an API host)
 * there is nothing to ask: the root gate shows the configuration error, so a made-up "offline"
 * strip must not cover it.
 */
function probeOnce(): Promise<ProbeResult> {
  if (!API_URL) {
    return Promise.resolve('up');
  }

  return new Promise((resolve) => {
    try {
      const xhr = new XMLHttpRequest();
      xhr.timeout = 4000;
      xhr.onload = () => resolve('up');
      xhr.onerror = () => resolve('down');
      xhr.ontimeout = () => resolve('slow');
      xhr.onabort = () => resolve('down');
      xhr.open('GET', `${serverOrigin()}/up`);
      xhr.send();
    } catch {
      resolve('down');
    }
  });
}

/** Pause between the two pings that must both fail before the app calls itself offline. */
const CONFIRM_DELAY_MS = 1500;

/**
 * The background check: true = reachable, false = confirmed unreachable, null = inconclusive.
 *
 * The offline strip pushes every screen's header down, so one stray failure must not
 * raise it: a first 'down' is confirmed by a second ping, and only two in a row count. A timeout
 * on either ping is inconclusive and leaves the current state alone.
 */
async function probeReachable(): Promise<boolean | null> {
  const first = await probeOnce();
  if (first === 'up') {
    return true;
  }
  if (first === 'slow') {
    return null;
  }

  await new Promise<void>((resolve) => setTimeout(resolve, CONFIRM_DELAY_MS));
  const second = await probeOnce();
  if (second === 'up') {
    return true;
  }

  return second === 'down' ? false : null;
}

export function useNetwork(): { online: boolean; offline: boolean } {
  const [online, setOnline] = useState(reachable);
  useEffect(() => subscribeNetwork(setOnline), []);
  return useMemo(() => ({ online, offline: !online }), [online]);
}

/** The first request after a reconnect can still fail: a screen gets this many tries, not one. */
const RELOADS_PER_RECONNECT = 3;
const RELOAD_PAUSE_MS = 4000;
const RELOAD_WINDOW_MS = 60_000;

/**
 * Loads a screen again once the connection is back when its load `failed`, so it does not keep
 * "Kamu sedang offline" over a working network, also when the request fails only after the
 * connection returned. A few tries in the first minute, then the buyer's "Coba lagi" is left.
 *
 * `reload` returns its promise (or clears the error when it starts): a try that began while the
 * one before it still ran would throw that one's answer away.
 */
export function useReloadOnReconnect(failed: boolean, reload: () => void | Promise<unknown>): void {
  const { offline } = useNetwork();
  const [left, setLeft] = useState(offline ? RELOADS_PER_RECONNECT : 0);
  const [running, setRunning] = useState(false);
  const latest = useRef(reload);

  useEffect(() => {
    latest.current = reload;
  });

  useEffect(() => {
    if (offline) {
      setLeft(RELOADS_PER_RECONNECT);
      return;
    }
    const id = setTimeout(() => setLeft(0), RELOAD_WINDOW_MS);
    return () => clearTimeout(id);
  }, [offline]);

  useEffect(() => {
    if (offline || running || !failed || left === 0) {
      return;
    }
    const id = setTimeout(
      () => {
        setLeft(left - 1);
        setRunning(true);
        void Promise.resolve(latest.current()).finally(() => setRunning(false));
      },
      left === RELOADS_PER_RECONNECT ? 0 : RELOAD_PAUSE_MS
    );
    return () => clearTimeout(id);
  }, [offline, running, failed, left]);
}

export function NetworkProvider({ children }: { children: ReactNode }) {
  const { offline } = useNetwork();
  const insets = useSafeAreaInsets();
  const [recovered, setRecovered] = useState(false);
  const [retrying, setRetrying] = useState(false);
  // Measured height of the offline / back-online strip, so top toasts start below it.
  const [stripHeight, setStripHeight] = useState(0);
  const wasOffline = useRef(false);

  useEffect(() => {
    let cancelled = false;

    async function probe(): Promise<void> {
      const reachableNow = await probeReachable();
      if (!cancelled && reachableNow !== null) {
        setReachable(reachableNow);
      }
    }

    void probe();

    const app = AppState.addEventListener('change', (state) => {
      if (state === 'active') {
        void probe();
      }
    });

    const target = typeof window !== 'undefined' ? window : undefined;
    const onOnline = () => {
      void probe();
    };
    const onOffline = () => setReachable(false);
    if (target && typeof target.addEventListener === 'function') {
      target.addEventListener('online', onOnline);
      target.addEventListener('offline', onOffline);
    }

    return () => {
      cancelled = true;
      app.remove();
      if (target && typeof target.removeEventListener === 'function') {
        target.removeEventListener('online', onOnline);
        target.removeEventListener('offline', onOffline);
      }
    };
  }, []);

  useEffect(() => {
    let cancelled = false;
    const id = setInterval(
      () => {
        void probeReachable().then((reachableNow) => {
          if (!cancelled && reachableNow !== null) {
            setReachable(reachableNow);
          }
        });
      },
      offline ? 3000 : 8000
    );
    return () => {
      cancelled = true;
      clearInterval(id);
    };
  }, [offline]);

  // Offline -> online shows a green "Kembali online" strip for 2 s, then it unmounts.
  useEffect(() => {
    if (offline) {
      wasOffline.current = true;
      setRecovered(false);
      announce(OFFLINE_COPY.message);
      return;
    }
    if (!wasOffline.current) {
      return;
    }
    wasOffline.current = false;
    setRecovered(true);
    announce(OFFLINE_COPY.recovered);
    const id = setTimeout(() => setRecovered(false), 2000);
    return () => clearTimeout(id);
  }, [offline]);

  const retry = useCallback(async () => {
    if (retrying) {
      return;
    }
    setRetrying(true);
    // A tap is an explicit question, so one ping is enough: only an answer brings the app back.
    const ok = (await probeOnce()) === 'up';
    if (ok) {
      setReachable(true);
    }
    setRetrying(false);
    if (!ok) {
      announce(OFFLINE_COPY.stillOffline);
    }
  }, [retrying]);

  const stripVisible = offline || recovered;
  const stripTop = Math.max(insets.top, 4) + 2;

  // The strip floats over the top of the app instead of sitting in flow. In flow it shrank the
  // navigator by its own height, and on Android the native stack screens did not follow
  // (react-native-screens sizes them natively): a screen kept its full height, shifted down by the
  // strip, so its bottom button / the tab bar went under the navigation bar. Floating keeps every
  // screen's frame unchanged; the screens get the strip's height as their top inset instead, so
  // each header pads below it. Every screen must read this context (useSafeAreaInsets, or the
  // components/safe-area-view wrapper): the native SafeAreaView ignores it.
  const childInsets = useMemo(
    () => (stripVisible ? { ...insets, top: Math.max(stripHeight, insets.top) } : insets),
    [insets, stripVisible, stripHeight]
  );

  return (
    <View style={{ flex: 1 }}>
      <SafeAreaInsetsContext.Provider value={childInsets}>
        <View style={{ flex: 1 }}>{children}</View>
      </SafeAreaInsetsContext.Provider>
      {offline ? (
        <View
          accessibilityLiveRegion="polite"
          onLayout={(event) => setStripHeight(event.nativeEvent.layout.height)}
          style={[styles.strip, styles.stripOffline, { paddingTop: stripTop }]}>
          <View style={styles.row}>
            <Icon as={WifiOff} size={13} strokeWidth={2.2} color={COLORS.white} />
            <Text
              numberOfLines={1}
              maxFontSizeMultiplier={1.2}
              style={[styles.title, styles.titleFill]}>
              {OFFLINE_COPY.banner}
            </Text>
            <Pressable
              role="button"
              disabled={retrying}
              hitSlop={{ top: 10, bottom: 10, left: 10, right: 10 }}
              android_ripple={{ color: 'rgba(255,255,255,0.28)', borderless: false }}
              onPress={() => void retry()}
              className="rounded-full active:opacity-70">
              <View style={[styles.retry, retrying && styles.retryPressed]}>
                {retrying ? (
                  <ActivityIndicator size="small" color={COLORS.white} style={styles.spinner} />
                ) : (
                  <Icon as={RefreshCw} size={11} strokeWidth={2.2} color={COLORS.white} />
                )}
                <Text numberOfLines={1} maxFontSizeMultiplier={1.2} style={styles.retryLabel}>
                  {retrying ? OFFLINE_COPY.retrying : OFFLINE_COPY.retry}
                </Text>
              </View>
            </Pressable>
          </View>
        </View>
      ) : recovered ? (
        <View
          accessibilityLiveRegion="polite"
          onLayout={(event) => setStripHeight(event.nativeEvent.layout.height)}
          style={[styles.strip, styles.stripOnline, { paddingTop: stripTop }]}>
          <View style={[styles.row, styles.rowCentered]}>
            <Icon as={CircleCheck} size={13} strokeWidth={2.2} color={COLORS.white} />
            <Text maxFontSizeMultiplier={1.2} style={styles.title}>
              {OFFLINE_COPY.recovered}
            </Text>
          </View>
        </View>
      ) : null}
      <ToastHost topInset={stripVisible && stripHeight > 0 ? stripHeight : undefined} />
    </View>
  );
}

/**
 * Layout for the offline / back-online strip. Both states share the padding and the row height, so
 * the bar does not change size when the connection comes back. Only COLORS and white overlays.
 */
const styles = StyleSheet.create({
  strip: {
    position: 'absolute',
    top: 0,
    left: 0,
    right: 0,
    zIndex: 10,
    elevation: 10,
    paddingBottom: 6,
    paddingHorizontal: 12,
    borderBottomWidth: StyleSheet.hairlineWidth,
    borderBottomColor: 'rgba(255,255,255,0.16)',
  },
  stripOffline: { backgroundColor: COLORS.warning },
  stripOnline: { backgroundColor: COLORS.success },
  row: {
    minHeight: 26,
    flexDirection: 'row',
    alignItems: 'center',
    gap: 6,
  },
  rowCentered: {
    justifyContent: 'center',
  },
  title: {
    fontSize: 12,
    lineHeight: 16,
    fontFamily: FONTS.semibold,
    color: COLORS.white,
  },
  titleFill: {
    flex: 1,
    marginRight: 4,
  },
  retry: {
    minHeight: 24,
    paddingHorizontal: 9,
    borderRadius: 999,
    flexDirection: 'row',
    alignItems: 'center',
    gap: 4,
    overflow: 'hidden',
    backgroundColor: 'rgba(255,255,255,0.18)',
    borderWidth: StyleSheet.hairlineWidth,
    borderColor: 'rgba(255,255,255,0.34)',
  },
  retryPressed: { opacity: 0.7 },
  retryLabel: {
    fontSize: 11,
    lineHeight: 14,
    fontFamily: FONTS.semibold,
    color: COLORS.white,
  },
  spinner: { transform: [{ scale: 0.62 }] },
});
