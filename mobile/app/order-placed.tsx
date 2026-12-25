import { Countdown } from '@/components/countdown';
import { EmptyState } from '@/components/empty-state';
import { LoginPrompt } from '@/components/login-prompt';
import { PaymentPanel } from '@/components/payment-panel';
import { CopyButton, StickyBar } from '@/components/shop';
import { DetailSkeleton } from '@/components/skeletons';
import { Button } from '@/components/ui/button';
import { Icon } from '@/components/ui/icon';
import { Text } from '@/components/ui/text';
import { announce, useReducedMotion } from '@/lib/a11y';
import { useAuth } from '@/lib/auth';
import {
  api,
  errorMessage,
  isOfflinePayment,
  offlinePaymentNote,
  paymentFromAction,
  PROVIDER_TIMEOUT_MS,
  syncServerClock,
  type OrderDetail,
} from '@/lib/api';
import { useCountdown, usePolling } from '@/lib/countdown';
import { formatDateTime, formatMoney } from '@/lib/format';
import { expiredPaymentMessage } from '@/lib/order-helpers';
import { isCancelled, orderStage } from '@/lib/order-status';
import { ripple } from '@/lib/ripple';
import { COLORS } from '@/lib/theme';
import { toast } from '@/lib/toast';
import { cn } from '@/lib/utils';
import { Stack, useFocusEffect, useLocalSearchParams, useRouter } from 'expo-router';
import { Check, CircleAlert, Clock, Receipt } from 'lucide-react-native';
import { useCallback, useEffect, useRef, useState } from 'react';
import { BackHandler, Pressable, ScrollView, View } from 'react-native';
import Animated, { FadeIn } from 'react-native-reanimated';
import { SafeAreaView } from '@/components/safe-area-view';

const MISSING_PAYMENT_NOTICE =
  'Instruksi pembayaran belum tersedia. Buka pesananmu untuk melanjutkan pembayaran.';

/**
 * The moment after "Bayar": a check, the order number, the total, a live countdown to the
 * payment deadline and the virtual account or QR code to pay with.
 *
 * It is not a <Screen>: that header's Back would return to a cart that has just been emptied.
 * Swipe-back is off, Android's back button goes to Beranda, and "Selesai" does the same. The
 * order is fetched here (not passed in), so re-entering the screen works too.
 */
export default function OrderPlacedScreen() {
  const { number, notice } = useLocalSearchParams<{ number: string; notice?: string }>();
  const router = useRouter();
  const { user } = useAuth();
  const reduceMotion = useReducedMotion();
  const [order, setOrder] = useState<OrderDetail | null>(null);
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState<string | null>(null);
  const wasPaid = useRef<boolean | null>(null);

  const goHome = useCallback(() => {
    // Pop back to the existing Beranda (and past any cart/product pages under this) instead of
    // stacking a second.
    if (router.canDismiss()) {
      router.dismissTo('/(tabs)');
    } else {
      router.replace('/(tabs)');
    }
  }, [router]);

  function openOrder() {
    // `from=placed` makes the order screen send Back to Beranda, so it never lands on the cart
    // that was just emptied (which can still sit under this screen).
    router.replace({
      pathname: '/order/[number]',
      params: { number, from: 'placed', ...(notice ? { notice } : {}) },
    });
  }

  const applyOrder = useCallback((received: OrderDetail) => {
    syncServerClock(received.server_time);
    // The panel renders `payment`: derive it from the neutral payment_action when present.
    const next = { ...received, payment: paymentFromAction(received, received.amount) };
    const nowPaid = next.payment_status === 'paid';
    const before = wasPaid.current;
    wasPaid.current = nowPaid;
    setOrder((current) =>
      current && JSON.stringify(current) === JSON.stringify(next) ? current : next
    );
    if (before === false && nowPaid) {
      toast.show({ tone: 'success', message: 'Pembayaran diterima' });
      announce('Pembayaran diterima');
    }
  }, []);

  const load = useCallback(async () => {
    if (!number) {
      setLoading(false);
      return;
    }
    try {
      const res = await api<{ data: OrderDetail }>(`/orders/${number}`);
      applyOrder(res.data);
      setLoadError(null);
    } catch (e) {
      setLoadError(errorMessage(e, 'Pesanan tidak ditemukan'));
    } finally {
      setLoading(false);
    }
  }, [number, applyOrder]);

  useFocusEffect(
    useCallback(() => {
      void load();
    }, [load])
  );

  // Android's back button leaves for Beranda, like "Selesai": going back would reach a cart that
  // has just been emptied.
  useFocusEffect(
    useCallback(() => {
      const subscription = BackHandler.addEventListener('hardwareBackPress', () => {
        goHome();
        return true;
      });

      return () => subscription.remove();
    }, [goHome])
  );

  useEffect(() => {
    announce('Pesanan berhasil dibuat');
  }, []);

  const payment = order?.payment ?? null;
  const hasPaymentDetails = Boolean(
    payment && (payment.virtual_account_number || payment.qris_string || payment.payment_url)
  );
  const countdown = useCountdown(payment?.expiry_date, () => void load());
  const paid = order?.payment_status === 'paid';
  const expired = countdown?.expired ?? false;
  const unpaid = order ? orderStage(order).key === 'unpaid' : false;

  // Paying from a banking app and coming back flips this screen to "Pembayaran diterima".
  usePolling(
    useCallback(async () => {
      if (!number) {
        return;
      }
      const res = await api<{ data: OrderDetail }>(`/orders/${number}`);
      applyOrder(res.data);
    }, [number, applyOrder]),
    Boolean(user) && unpaid && hasPaymentDetails && !expired
  );

  // The payment sheet was dismissed: look at the status once without nagging about "not paid yet".
  const checkAfterSheet = useCallback(async () => {
    if (!number) {
      return;
    }
    try {
      await api(`/orders/${number}/sync-payment`, {
        method: 'POST',
        timeoutMs: PROVIDER_TIMEOUT_MS,
      });
      await load();
    } catch {
      // The poll will pick it up.
    }
  }, [number, load]);

  const showPayment = Boolean(order) && unpaid && hasPaymentDetails && !expired;
  const cancelled = order ? isCancelled(order) : false;
  // Manual / COD: nothing to pay in the app, so no instructions is expected, not a failure.
  const offline = order !== null && unpaid && isOfflinePayment(order);
  const offlineNote = order ? offlinePaymentNote(order) : null;
  const missingPayment =
    Boolean(order) && !paid && !cancelled && !showPayment && (!offline || Boolean(notice));
  const title = paid
    ? 'Pembayaran diterima'
    : cancelled
      ? 'Pesanan dibatalkan'
      : missingPayment
        ? 'Pesanan dibuat'
        : 'Pesanan berhasil dibuat';
  const subtitle = paid
    ? 'Pesananmu sedang disiapkan'
    : cancelled
      ? 'Batas pembayaran sudah lewat dan pesanan dibatalkan'
      : missingPayment
        ? null
        : offline
          ? 'Selesaikan pembayaran sesuai instruksi di bawah'
          : 'Selesaikan pembayaran agar pesananmu segera diproses';
  // The icon says what is true now: done, needs attention, or waiting for the buyer to pay.
  const status: 'done' | 'alert' | 'waiting' =
    paid || (offline && !missingPayment)
      ? 'done'
      : cancelled || missingPayment
        ? 'alert'
        : 'waiting';

  return (
    <SafeAreaView className="flex-1 bg-om-navy" edges={['top']}>
      <Stack.Screen options={{ gestureEnabled: false }} />

      <View className="min-h-[52px] flex-row items-center bg-om-navy px-1">
        <View className="w-20" />
        <Text
          role="heading"
          aria-level={1}
          numberOfLines={1}
          maxFontSizeMultiplier={1.2}
          className="flex-1 text-center text-[16px] font-bold text-white">
          Pesanan dibuat
        </Text>
        <View className="w-20 items-end">
          <Pressable
            accessibilityRole="button"
            accessibilityLabel="Selesai, ke beranda"
            onPress={goHome}
            android_ripple={ripple.onNavy}
            className="h-11 min-w-11 items-center justify-center px-3 active:opacity-70">
            <Text maxFontSizeMultiplier={1.2} className="text-[14px] font-bold text-white">
              Selesai
            </Text>
          </Pressable>
        </View>
      </View>

      <View className="flex-1 bg-om-surface">
        {!user ? (
          // The session ended under this screen (signed in on another device): no refresh comes
          // through any more, so the payment status it shows could be out of date.
          <LoginPrompt
            icon={Receipt}
            title="Masuk untuk melihat pesanan"
            body="Sesimu berakhir. Pesanan ini tersimpan di akunmu: masuk lagi untuk melihat status pembayarannya."
            redirect={`/order/${number}`}
            className="bg-om-surface"
          />
        ) : loading && !order ? (
          <View accessibilityLiveRegion="polite" className="flex-1 overflow-hidden">
            <Text className="absolute h-px w-px opacity-0">Memuat…</Text>
            <DetailSkeleton />
          </View>
        ) : !order ? (
          <EmptyState
            tone="error"
            title="Pesananmu sudah dibuat"
            message={`${loadError ?? 'Detail pesanan belum bisa dimuat.'} Kamu bisa membukanya dari daftar pesanan.`}
            actionLabel="Coba lagi"
            onAction={() => {
              setLoading(true);
              void load();
            }}
            secondaryLabel="Lihat pesanan"
            onSecondary={openOrder}
            className="bg-om-surface"
          />
        ) : (
          <>
            <ScrollView className="flex-1" contentContainerClassName="pb-4">
              <View className="items-center bg-white px-6 pb-5 pt-6">
                <Animated.View
                  entering={reduceMotion ? undefined : FadeIn.duration(220)}
                  className={cn(
                    'size-14 items-center justify-center rounded-full',
                    status === 'done' && 'bg-om-success-soft',
                    status === 'alert' && 'bg-om-sale-soft',
                    status === 'waiting' && 'bg-om-navy-soft'
                  )}>
                  {status === 'done' ? (
                    <Icon as={Check} size={26} color={COLORS.success} strokeWidth={2} />
                  ) : status === 'alert' ? (
                    <Icon as={CircleAlert} size={26} color={COLORS.saleText} strokeWidth={1.75} />
                  ) : (
                    <Icon as={Clock} size={26} color={COLORS.navy} strokeWidth={1.75} />
                  )}
                </Animated.View>
                <Text
                  role="heading"
                  aria-level={2}
                  className="mt-4 text-center text-[20px] font-semibold text-foreground">
                  {title}
                </Text>
                {subtitle ? (
                  <Text className="mt-1 text-center text-[13px] leading-5 text-muted-foreground">
                    {subtitle}
                  </Text>
                ) : null}
              </View>

              <View className="mx-4 mt-4 overflow-hidden rounded-xl border border-border bg-white">
                <View className="gap-1 p-4">
                  <View className="flex-row items-center justify-between py-1">
                    <Text className="text-[13px] text-muted-foreground">No. pesanan</Text>
                    <View className="flex-row items-center gap-2">
                      <Text
                        selectable
                        style={{ fontVariant: ['tabular-nums'] }}
                        className="text-[13px] font-semibold">
                        {order.number}
                      </Text>
                      <CopyButton value={order.number} label="Salin nomor" />
                    </View>
                  </View>
                  <View className="flex-row items-center justify-between py-1">
                    <Text className="text-[13px] text-muted-foreground">Total belanja</Text>
                    <Text
                      style={{ fontVariant: ['tabular-nums'] }}
                      className="text-[18px] font-semibold text-om-navy">
                      {formatMoney(order.amount, order.currency)}
                    </Text>
                  </View>

                  {showPayment && countdown ? (
                    <View
                      className={cn(
                        'mt-2 rounded-lg px-3 py-2.5',
                        countdown.urgent ? 'bg-om-sale-soft' : 'bg-om-surface'
                      )}>
                      <View className="flex-row items-center gap-2">
                        <Icon
                          as={Clock}
                          size={16}
                          strokeWidth={1.5}
                          className={
                            countdown.urgent ? 'text-om-sale-text' : 'text-muted-foreground'
                          }
                        />
                        <Text
                          className={cn(
                            'flex-1 text-[13px] font-medium',
                            countdown.urgent ? 'text-om-sale-text' : 'text-muted-foreground'
                          )}>
                          Bayar dalam
                        </Text>
                        <Countdown state={countdown} size="lg" />
                      </View>
                      {payment?.expiry_date ? (
                        <Text
                          className={cn(
                            'mt-1 text-[12px]',
                            countdown.urgent ? 'text-om-sale-text' : 'text-muted-foreground'
                          )}>
                          Batas bayar {formatDateTime(payment.expiry_date)}
                        </Text>
                      ) : null}
                    </View>
                  ) : null}
                </View>

                {showPayment ? (
                  <>
                    <View className="border-t border-dashed border-border" />
                    <View className="p-4">
                      <Text
                        role="heading"
                        aria-level={3}
                        className="mb-3 text-[14px] font-semibold text-foreground">
                        Instruksi pembayaran
                      </Text>
                      <PaymentPanel
                        compact
                        canRetry={order?.can_retry_payment ?? false}
                        payment={payment}
                        currency={order?.currency}
                        onClosed={() => void checkAfterSheet()}
                      />
                    </View>
                  </>
                ) : null}

                {offline && order ? (
                  <>
                    <View className="border-t border-dashed border-border" />
                    <View className="p-4">
                      <Text
                        role="heading"
                        aria-level={3}
                        className="mb-2 text-[14px] font-semibold text-foreground">
                        Pembayaran
                      </Text>
                      <Text
                        selectable
                        className={cn(
                          'text-[13px] leading-5',
                          offlineNote?.copyable ? 'text-foreground' : 'text-muted-foreground'
                        )}>
                        {offlineNote?.text ??
                          'Pembayaran tidak dilakukan di aplikasi. Kami konfirmasi setelah pembayaran diterima.'}
                      </Text>
                      {offlineNote?.copyable ? (
                        <View className="mt-2 items-start">
                          <CopyButton value={offlineNote.text} label="Salin instruksi" />
                        </View>
                      ) : null}
                    </View>
                  </>
                ) : null}
              </View>

              {missingPayment ? (
                <View
                  accessibilityRole="alert"
                  className="mx-4 mt-3 flex-row items-start gap-2 rounded-lg bg-om-sale-soft px-3 py-3">
                  <Icon
                    as={CircleAlert}
                    size={16}
                    strokeWidth={1.5}
                    className="mt-0.5 text-om-sale"
                  />
                  <Text className="flex-1 text-[13px] leading-5 text-om-sale-text">
                    {expired
                      ? expiredPaymentMessage(Boolean(order?.can_retry_payment), 'placed')
                      : (notice ?? MISSING_PAYMENT_NOTICE)}
                  </Text>
                </View>
              ) : null}
            </ScrollView>

            <StickyBar>
              <Button onPress={openOrder} className="min-h-11 rounded-lg">
                <Text className="font-semibold">
                  {showPayment ? 'Lihat cara bayar' : 'Lihat pesanan'}
                </Text>
              </Button>
              <Pressable
                accessibilityRole="button"
                onPress={goHome}
                className="mt-1 min-h-11 items-center justify-center active:opacity-60">
                <Text className="text-[14px] font-semibold text-om-navy">Kembali ke beranda</Text>
              </Pressable>
            </StickyBar>
          </>
        )}
      </View>
    </SafeAreaView>
  );
}
