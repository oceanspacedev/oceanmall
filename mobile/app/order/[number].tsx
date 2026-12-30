import { EmptyState } from '@/components/empty-state';
import { ErrorBanner } from '@/components/error-banner';
import { KeyboardAvoider } from '@/components/keyboard-avoider';
import { BrandRefreshControl } from '@/components/brand-refresh-control';
import { LoginPrompt } from '@/components/login-prompt';
import { OrderStepper } from '@/components/order-stepper';
import { PaymentPanel } from '@/components/payment-panel';
import { ProductImage } from '@/components/product-image';
import { ReviewSheet, type ReviewResult, type ReviewTarget } from '@/components/review-sheet';
import { Screen } from '@/components/screen';
import {
  CopyButton,
  LogoImage,
  MenuRow,
  QtyStepper,
  Section,
  StickyBar,
  SummaryRow,
} from '@/components/shop';
import { DetailSkeleton } from '@/components/skeletons';
import { Field } from '@/components/field';
import { Button } from '@/components/ui/button';
import { Icon } from '@/components/ui/icon';
import { Text } from '@/components/ui/text';
import { useBottomPad } from '@/components/safe-area-view';
import {
  api,
  errorMessage,
  isOfflinePayment,
  offlinePaymentNote,
  paymentFromAction,
  PROVIDER_TIMEOUT_MS,
  serverNow,
  syncServerClock,
  type OrderDetail,
} from '@/lib/api';
import { announce } from '@/lib/a11y';
import { useAuth } from '@/lib/auth';
import { bundleLines, bundleSpeech } from '@/lib/bundle-helpers';
import { courierLabel, streetLine } from '@/lib/checkout-helpers';
import { confirmAlert } from '@/lib/confirm';
import { TimeoutError, useReloadOnReconnect } from '@/lib/network';
import { HAS_SUPPORT_CHANNEL, sendSupportMessage } from '@/lib/support';
import { usePolling } from '@/lib/countdown';
import {
  formatDate,
  formatDateTime,
  formatIdr,
  formatMoney,
  mediaUrl,
  parseApiDate,
  statusLabel,
} from '@/lib/format';
import {
  canConfirmOrderReceived,
  canTrackShipment,
  paymentNeedsRenewal,
  returnQuantity,
  returnableQuantity,
  trackingToastMessage,
  trimmedAwb,
} from '@/lib/order-helpers';
import {
  canReviewOrder,
  isCancelled,
  isPaid,
  orderStage,
  orderSteps,
  paidAfterRefunds,
} from '@/lib/order-status';
import {
  addEvidencePhotos,
  evidenceSkippedMessage,
  RETURN_EVIDENCE_MAX_FILES,
  RETURN_UPLOAD_TIMEOUT_MS,
  type EvidencePhoto,
} from '@/lib/return-evidence';
import { getSecureItem, setSecureItem } from '@/lib/storage';
import { filePart } from '@/lib/upload';
import type { UploadPart } from '@/lib/upload-helpers';
import { toast } from '@/lib/toast';
import { useRefresh } from '@/lib/use-refresh';
import { ripple } from '@/lib/ripple';
import { cn } from '@/lib/utils';
import { Image } from 'expo-image';
import * as ImagePicker from 'expo-image-picker';
import {
  Link,
  Stack,
  useFocusEffect,
  useLocalSearchParams,
  useNavigation,
  useRouter,
} from 'expo-router';
import {
  Check,
  CircleCheckBig,
  Clock,
  Headset,
  MapPin,
  PackageOpen,
  Receipt,
  Truck,
  X,
  XCircle,
  type LucideIcon,
} from 'lucide-react-native';
import { useCallback, useEffect, useRef, useState } from 'react';
import { Keyboard, Linking, Platform, Pressable, ScrollView, TextInput, View } from 'react-native';

/** The status line: one state colour for its icon and its label. */
const STAGE_STYLE: Record<string, { fg: string; icon: LucideIcon }> = {
  unpaid: { fg: 'text-om-warning', icon: Clock },
  processing: { fg: 'text-om-navy', icon: PackageOpen },
  shipped: { fg: 'text-om-navy', icon: Truck },
  completed: { fg: 'text-om-success', icon: CircleCheckBig },
  cancelled: { fg: 'text-muted-foreground', icon: XCircle },
};

const RETURN_REASONS = ['Barang rusak / cacat', 'Barang tidak sesuai', 'Barang kurang lengkap'];

/** Tracking rows shown before "Lihat semua riwayat". */
const HISTORY_PREVIEW = 6;
/** Toasts clear the sticky action bar by this much. */
const BAR_OFFSET = 96;

function reviewedKey(userId: number, slug: string): string {
  // SecureStore keys may only hold letters, digits, '.', '-' and '_' (a ':' throws).
  return `oceanmall.reviewed.${userId}.${slug.replace(/[^A-Za-z0-9._-]/g, '_')}`;
}

export default function OrderScreen() {
  const { number, notice, from } = useLocalSearchParams<{
    number: string;
    notice?: string;
    from?: string;
  }>();
  const { user } = useAuth();
  const router = useRouter();
  const navigation = useNavigation();
  // Without the StickyBar nothing else clears the Android navigation bar.
  const bottomPad = useBottomPad(16);
  // Opened by "Lihat pesanan" right after checkout (order-placed passes `from=placed`).
  const fromPlaced = from === 'placed';
  const [order, setOrder] = useState<OrderDetail | null>(null);
  // True only until the first answer: later focus reloads keep the page on screen.
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [busyAction, setBusyAction] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  // Bumped when the payment deadline passes, so the "renew" check is re-evaluated.
  const [now, setNow] = useState(() => serverNow());
  const [noticeDismissed, setNoticeDismissed] = useState(false);
  const [justPaid, setJustPaid] = useState(false);
  const [expandedTracking, setExpandedTracking] = useState<Record<number, boolean>>({});
  const [reviewed, setReviewed] = useState<Record<string, boolean>>({});
  const [reviewing, setReviewing] = useState<ReviewTarget | null>(null);
  const [reviewOpen, setReviewOpen] = useState(false);
  const [returnOpen, setReturnOpen] = useState(false);
  const [returnReason, setReturnReason] = useState('Barang rusak / cacat');
  const [returnDescription, setReturnDescription] = useState('');
  const [returnQuantities, setReturnQuantities] = useState<Record<number, number>>({});
  const [returnPhotos, setReturnPhotos] = useState<EvidencePhoto[]>([]);
  const [proofOpen, setProofOpen] = useState(false);
  const [proofBank, setProofBank] = useState('');
  const [proofSenderName, setProofSenderName] = useState('');
  const [proofAmount, setProofAmount] = useState('');
  // The picked proof: a browser File on web, a photo read from the device on Android and iOS.
  const [proofFile, setProofFile] = useState<{ part: Blob | UploadPart; name: string } | null>(
    null
  );
  const wasPaid = useRef<boolean | null>(null);
  const busyRef = useRef(false);
  const proofNameRef = useRef<TextInput>(null);
  const proofAmountRef = useRef<TextInput>(null);
  const busy = busyAction !== null;
  const userId = user?.id ?? null;

  // A different order (or account) starts clean.
  useEffect(() => {
    setOrder(null);
    setLoading(true);
    setLoadError(null);
    setError(null);
    setNoticeDismissed(false);
    setJustPaid(false);
    setReviewed({});
    wasPaid.current = null;
  }, [number, userId]);

  const applyOrder = useCallback((received: OrderDetail) => {
    syncServerClock(received.server_time);
    setNow(serverNow());
    // The panel renders `payment`: derive it from the neutral payment_action when present.
    const next = { ...received, payment: paymentFromAction(received, received.amount) };
    const nowPaid = isPaid(next);
    const before = wasPaid.current;
    wasPaid.current = nowPaid;
    // Polling returns the same payload most of the time: keep the old object so nothing re-renders.
    setOrder((current) =>
      current && JSON.stringify(current) === JSON.stringify(next) ? current : next
    );
    setProofAmount((current) => (current ? current : String(received.amount ?? '')));
    // Paid and cancelled since the last look: the refund sentence above is the news then.
    if (before === false && nowPaid && orderStage(next).key !== 'cancelled') {
      setError(null);
      setJustPaid(true);
      toast.show({ tone: 'success', message: 'Pembayaran diterima' });
      announce('Pembayaran diterima');
    }
  }, []);

  const load = useCallback(async () => {
    if (!number || userId === null) {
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
  }, [number, userId, applyOrder]);

  useFocusEffect(
    useCallback(() => {
      void load();
    }, [load])
  );

  const handleRefresh = useCallback(() => {
    setError(null);
    return load();
  }, [load]);

  // A load that failed while offline is tried again once the connection is back.
  useReloadOnReconnect(loadError !== null, () => load());

  const { refreshing, onRefresh } = useRefresh(handleRefresh);

  // Right after checkout the screen under this one is the cart that has just been emptied (or
  // the product page), so Back, from the header arrow or Android's button, goes to Beranda
  // instead, like "Selesai" and Back on order-placed. Other removals (dismissTo) pass through.
  useEffect(() => {
    if (!fromPlaced) {
      return;
    }

    return navigation.addListener('beforeRemove', (event) => {
      const type = event.data.action.type;
      if (type !== 'GO_BACK' && type !== 'POP') {
        return;
      }
      event.preventDefault();
      // Outside the event, so the new navigation is not dispatched while this one is running.
      setTimeout(() => {
        if (router.canDismiss()) {
          router.dismissTo('/(tabs)');
        } else {
          router.replace('/(tabs)');
        }
      }, 0);
    });
  }, [fromPlaced, navigation, router]);

  // Reviewed products are remembered per account, so "Sudah diulas" survives leaving the screen.
  useEffect(() => {
    if (!order || userId === null || !canReviewOrder(order)) {
      return;
    }
    let cancelled = false;
    for (const item of order.items) {
      if (!item.slug) {
        continue;
      }
      const slug = item.slug;
      getSecureItem(reviewedKey(userId, slug))
        .then((value) => {
          if (!cancelled && value === '1') {
            setReviewed((current) => (current[slug] ? current : { ...current, [slug]: true }));
          }
        })
        .catch(() => {});
    }

    return () => {
      cancelled = true;
    };
  }, [order, userId]);

  useEffect(() => {
    if (!justPaid) {
      return;
    }
    const timer = setTimeout(() => setJustPaid(false), 6000);

    return () => clearTimeout(timer);
  }, [justPaid]);

  const stage = order ? orderStage(order) : null;
  // From the payment itself, not the stage: an unpaid order that already shipped (COD, or an AWB
  // typed before the transfer arrived) still has to be payable.
  const unpaid = order
    ? !isCancelled(order) && order.status !== 'completed' && !isPaid(order)
    : false;
  const offline = order ? isOfflinePayment(order) : false;
  const paidAfterRefund = order
    ? paidAfterRefunds(order, order.amount, order.breakdown?.refunded ?? 0)
    : null;
  const offlineNote = order ? offlinePaymentNote(order) : null;
  const needsOnlinePayment = unpaid && !offline;
  const paymentExpiry = parseApiDate(order?.payment?.expiry_date)?.getTime();
  const paymentExpired = paymentExpiry !== undefined && paymentExpiry <= now;

  // Paid in a banking app and came back: the status flips without a tap. It stops once the order
  // is paid, cancelled or past its deadline (the deadline handler refetches once itself).
  usePolling(
    useCallback(async () => {
      if (!number) {
        return;
      }
      const res = await api<{ data: OrderDetail }>(`/orders/${number}`);
      applyOrder(res.data);
    }, [number, applyOrder]),
    needsOnlinePayment && !paymentExpired
  );

  async function run(action: string, task: () => Promise<void>) {
    if (busyRef.current) {
      return;
    }
    busyRef.current = true;
    setBusyAction(action);
    setError(null);
    try {
      await task();
    } catch (e) {
      setError(errorMessage(e));
    } finally {
      busyRef.current = false;
      setBusyAction(null);
    }
  }

  async function syncPayment(quiet = false) {
    if (!order || busy) {
      return;
    }
    const orderNumber = order.number;
    const task = async () => {
      const res = await api<{
        data: {
          payment_status: string;
          payment: OrderDetail['payment'];
          payment_action?: OrderDetail['payment_action'];
        };
      }>(`/orders/${orderNumber}/sync-payment`, {
        method: 'POST',
        // Waits on the payment gateway, not the catalog's 8 s.
        timeoutMs: PROVIDER_TIMEOUT_MS,
      });
      if (isPaid(res.data)) {
        await load();
        return;
      }
      setOrder((current) =>
        current
          ? {
              ...current,
              payment_status: res.data.payment_status,
              payment_action: res.data.payment_action,
              payment: paymentFromAction(res.data, current.amount),
            }
          : current
      );
      if (!quiet) {
        toast.show({
          tone: 'info',
          message: 'Pembayaran belum diterima. Coba lagi beberapa saat setelah membayar.',
          bottomOffset: BAR_OFFSET,
        });
      }
    };

    if (quiet) {
      // Closing the payment sheet is not a request to be told "not paid yet".
      try {
        await task();
      } catch {
        // The poll and the pull-to-refresh will pick it up.
      }
      return;
    }
    await run('sync', task);
  }

  async function retryPayment() {
    if (!order || busy) {
      return;
    }
    await run('retry', async () => {
      let res: {
        data: { payment: OrderDetail['payment']; payment_action?: OrderDetail['payment_action'] };
      };
      try {
        res = await api(`/orders/${order.number}/retry-payment`, {
          method: 'POST',
          // Waits on the payment gateway, not the catalog's 8 s.
          timeoutMs: PROVIDER_TIMEOUT_MS,
        });
      } catch (e) {
        // The server may still have created the payment: refetch so it shows up (polling is off
        // once the old one has expired), then report the timeout.
        if (e instanceof TimeoutError) {
          void load();
        }
        throw e;
      }
      setNow(serverNow());
      setNoticeDismissed(true);
      setOrder((current) =>
        current
          ? {
              ...current,
              payment_action: res.data.payment_action,
              payment: paymentFromAction(res.data, current.amount),
            }
          : current
      );
    });
  }

  async function trackShipment(shipmentId: number) {
    if (!order || busy) {
      return;
    }
    await run(`track-${shipmentId}`, async () => {
      const res = await api<{ data: OrderDetail; tracking_refreshed?: boolean }>(
        `/orders/${order.number}/shipments/${shipmentId}/track`,
        { method: 'POST', timeoutMs: PROVIDER_TIMEOUT_MS }
      );
      applyOrder(res.data);
      toast.show({
        tone: res.tracking_refreshed === false ? 'info' : 'success',
        // false: the parcel is final or was refreshed minutes ago (stored tracking returned).
        message: trackingToastMessage(res.tracking_refreshed),
        bottomOffset: BAR_OFFSET,
      });
    });
  }

  function cancelOrder() {
    if (!order || busy) {
      return;
    }
    const orderNumber = order.number;
    confirmAlert(
      'Batalkan pesanan?',
      'Pesanan ini tidak bisa dilanjutkan lagi.' +
        ((order.breakdown?.discount ?? 0) > 0 ? ' Kupon yang dipakai bisa kamu pakai lagi.' : '') +
        (order.payment_action?.kind === 'instructions' || order.payment_action?.kind === 'qr'
          ? ' Setelah dibatalkan, jangan bayar lagi VA atau QR pesanan ini.'
          : ''),
      [
        { text: 'Kembali', style: 'cancel' },
        {
          text: 'Ya, batalkan',
          style: 'destructive',
          onPress: () =>
            void run('cancel', async () => {
              const res = await api<{ data: OrderDetail }>(`/orders/${orderNumber}/cancel`, {
                method: 'POST',
                body: JSON.stringify({ reason: 'Dibatalkan oleh pelanggan via aplikasi' }),
              });
              applyOrder(res.data);
              toast.show({
                tone: 'success',
                message: 'Pesanan berhasil dibatalkan.',
                bottomOffset: BAR_OFFSET,
              });
            }),
        },
      ]
    );
  }

  function confirmReceived() {
    if (!order) {
      return;
    }
    const orderNumber = order.number;
    confirmAlert(
      'Pesanan sudah diterima?',
      'Pastikan paket sudah sampai dan sesuai pesanan. Setelah dikonfirmasi, pesanan ditandai selesai.',
      [
        { text: 'Batal', style: 'cancel' },
        {
          text: 'Ya, sudah diterima',
          onPress: () =>
            void run('confirm', async () => {
              const res = await api<{ data: OrderDetail }>(
                `/orders/${orderNumber}/confirm-received`,
                { method: 'POST' }
              );
              applyOrder(res.data);
              const first = res.data.items.find((item) => item.slug && !reviewed[item.slug ?? '']);
              toast.show({
                tone: 'success',
                message: 'Pesanan selesai. Terima kasih.',
                bottomOffset: BAR_OFFSET,
                action:
                  first && first.slug && canReviewOrder(res.data)
                    ? {
                        label: 'Beri ulasan',
                        onPress: () =>
                          openReview({
                            slug: first.slug as string,
                            name: first.name,
                            thumbnail: first.thumbnail,
                          }),
                      }
                    : undefined,
              });
            }),
        },
      ]
    );
  }

  function openReview(target: ReviewTarget) {
    setReviewing(target);
    setReviewOpen(true);
  }

  function onReviewed(result: ReviewResult) {
    setReviewed((current) => ({ ...current, [result.slug]: true }));
    if (userId !== null) {
      setSecureItem(reviewedKey(userId, result.slug), '1').catch(() => {});
    }
  }

  async function askForHelp() {
    if (!order) {
      return;
    }
    const opened = await sendSupportMessage(
      `Halo OceanMall, saya butuh bantuan untuk pesanan ${order.number}.`,
      `Bantuan pesanan ${order.number}`
    );
    if (!opened) {
      toast.show({
        tone: 'error',
        message: 'WhatsApp dan email belum bisa dibuka di perangkat ini.',
      });
    }
  }

  if (!user) {
    return (
      <Screen title="Detail pesanan">
        <LoginPrompt
          icon={Receipt}
          title="Masuk untuk melihat pesanan"
          body="Pesanan ini tersimpan di akunmu. Masuk dulu untuk membukanya."
          redirect={`/order/${number}`}
        />
      </Screen>
    );
  }

  if (loading && !order) {
    return <Screen title="Detail pesanan" loading={<DetailSkeleton />} />;
  }

  if (!order || !stage) {
    return (
      <Screen title="Detail pesanan">
        <EmptyState
          tone="error"
          title="Pesanan tidak bisa dibuka"
          message={loadError ?? 'Pesanan tidak ditemukan'}
          actionLabel="Coba lagi"
          onAction={() => {
            setLoading(true);
            void load();
          }}
        />
      </Screen>
    );
  }

  function openInvoice() {
    if (!order?.invoice_url) {
      return;
    }
    void Linking.openURL(order.invoice_url);
  }

  // A file from the browser on web; on a phone, a photo through the same system picker as the
  // return photos (no photo-library permission is requested).
  async function pickProofFile() {
    if (Platform.OS === 'web') {
      if (typeof document === 'undefined') {
        return;
      }
      const input = document.createElement('input');
      input.type = 'file';
      input.accept = '.jpg,.jpeg,.png,.webp,.pdf';
      input.onchange = () => {
        const picked = input.files?.[0] ?? null;
        setProofFile(picked ? { part: picked, name: picked.name } : null);
      };
      input.click();
      return;
    }
    try {
      const result = await ImagePicker.launchImageLibraryAsync({
        mediaTypes: ['images'],
        quality: 0.7,
        // JPEG instead of the HEIC originals, which the proof API refuses.
        preferredAssetRepresentationMode:
          ImagePicker.UIImagePickerPreferredAssetRepresentationMode.Compatible,
      });
      if (result.canceled) {
        return;
      }
      const { photos, skipped } = addEvidencePhotos([], result.assets, 'bukti-transfer');
      const notice = evidenceSkippedMessage(skipped);
      if (notice) {
        toast.show({ tone: 'error', message: notice, bottomOffset: BAR_OFFSET });
      }
      if (photos[0]) {
        setError(null);
        setProofFile({ part: filePart(photos[0]), name: photos[0].name });
      }
    } catch {
      toast.show({
        tone: 'error',
        message: 'Foto belum bisa ditambahkan. Coba lagi, ya.',
        bottomOffset: BAR_OFFSET,
      });
    }
  }

  async function submitProof() {
    if (!order || busy) {
      return;
    }
    if (!proofFile) {
      setError(
        Platform.OS === 'web'
          ? 'Pilih file bukti transfer terlebih dahulu (.jpg, .png, atau .pdf).'
          : 'Pilih foto bukti transfer terlebih dahulu.'
      );
      return;
    }
    // The form closes on success: a keyboard left open would outlive the field it served.
    Keyboard.dismiss();
    const formData = new FormData();
    formData.append('proof', proofFile.part as Blob);
    if (proofBank.trim()) {
      formData.append('sender_bank', proofBank.trim());
    }
    if (proofSenderName.trim()) {
      formData.append('sender_name', proofSenderName.trim());
    }
    if (proofAmount.trim()) {
      formData.append('transfer_amount', proofAmount.trim());
    }
    const orderNumber = order.number;
    await run('proof', async () => {
      const res = await api<{ data: OrderDetail }>(`/orders/${orderNumber}/payment-proof`, {
        method: 'POST',
        body: formData,
        // A photo of up to 5 MB over a phone connection.
        timeoutMs: RETURN_UPLOAD_TIMEOUT_MS,
      });
      applyOrder(res.data);
      setProofOpen(false);
      setProofFile(null);
      toast.show({
        tone: 'success',
        message: 'Bukti transfer berhasil diunggah.',
        bottomOffset: BAR_OFFSET,
      });
    });
  }

  // Gallery photos come through the system picker (no photo-library permission is requested);
  // the camera asks for its permission on first use.
  async function addReturnPhotos(source: 'library' | 'camera') {
    const remaining = RETURN_EVIDENCE_MAX_FILES - returnPhotos.length;
    if (remaining <= 0) {
      return;
    }
    const options: ImagePicker.ImagePickerOptions = {
      mediaTypes: ['images'],
      quality: 0.7,
      // JPEG instead of the HEIC originals, which the return API refuses.
      preferredAssetRepresentationMode:
        ImagePicker.UIImagePickerPreferredAssetRepresentationMode.Compatible,
    };
    try {
      if (source === 'camera') {
        const permission = await ImagePicker.requestCameraPermissionsAsync();
        if (!permission.granted) {
          toast.show({
            tone: 'error',
            message: 'Izin kamera belum diberikan. Aktifkan di Pengaturan, atau pilih dari galeri.',
            bottomOffset: BAR_OFFSET,
          });
          return;
        }
      }
      const result =
        source === 'camera'
          ? await ImagePicker.launchCameraAsync(options)
          : await ImagePicker.launchImageLibraryAsync({
              ...options,
              allowsMultipleSelection: true,
              selectionLimit: remaining,
            });
      if (result.canceled) {
        return;
      }
      const { photos, skipped } = addEvidencePhotos(returnPhotos, result.assets);
      setReturnPhotos(photos);
      const notice = evidenceSkippedMessage(skipped);
      if (notice) {
        toast.show({ tone: 'error', message: notice, bottomOffset: BAR_OFFSET });
      }
    } catch {
      toast.show({
        tone: 'error',
        message: 'Foto belum bisa ditambahkan. Coba lagi, ya.',
        bottomOffset: BAR_OFFSET,
      });
    }
  }

  async function submitReturnRequest() {
    if (!order || busy) {
      return;
    }
    const items = order.items
      .filter(
        (item): item is OrderDetail['items'][number] & { id: number } =>
          typeof item.id === 'number' && returnQuantity(item, returnQuantities[item.id]) > 0
      )
      .map((item) => ({
        order_item_id: item.id,
        qty: returnQuantity(item, returnQuantities[item.id]),
      }));
    if (items.length === 0) {
      setError('Pilih minimal 1 barang yang ingin diretur.');
      return;
    }
    Keyboard.dismiss();
    const form = new FormData();
    form.append('reason', returnReason);
    if (returnDescription.trim()) {
      form.append('description', returnDescription.trim());
    }
    items.forEach((item, index) => {
      form.append(`items[${index}][order_item_id]`, String(item.order_item_id));
      form.append(`items[${index}][qty]`, String(item.qty));
    });
    for (const photo of returnPhotos) {
      form.append('evidence[]', filePart(photo) as unknown as Blob);
    }
    const orderNumber = order.number;
    await run('return', async () => {
      const res = await api<{ data: OrderDetail }>(`/orders/${orderNumber}/returns`, {
        method: 'POST',
        body: form,
        timeoutMs: returnPhotos.length > 0 ? RETURN_UPLOAD_TIMEOUT_MS : undefined,
      });
      applyOrder(res.data);
      setReturnOpen(false);
      setReturnDescription('');
      setReturnPhotos([]);
      toast.show({
        tone: 'success',
        message: 'Pengajuan retur terkirim.',
        bottomOffset: BAR_OFFSET,
      });
    });
  }

  const style = STAGE_STYLE[stage.key] ?? STAGE_STYLE.processing;
  const canConfirm = canConfirmOrderReceived(order);
  const reviewable = canReviewOrder(order);
  const firstSlug = order.items.find((item) => item.slug)?.slug;
  const hasMainAction =
    needsOnlinePayment || canConfirm || (stage.key === 'completed' && Boolean(firstSlug));
  const showStickyBar =
    needsOnlinePayment ||
    canConfirm ||
    Boolean(order.can_cancel) ||
    (stage.key === 'completed' && Boolean(firstSlug)) ||
    Boolean(error);

  // Waiting for payment, the proof form sits right under the payment note that names the account
  // to pay; afterwards the proofs and their review come after the order's contents.
  const proofSection =
    order.can_upload_payment_proof || (order.payment_proofs?.length ?? 0) > 0 ? (
      <Section title="Bukti transfer bank">
        {(order.payment_proofs?.length ?? 0) > 0 ? (
          <View className="gap-2">
            {order.payment_proofs!.map((proof) => (
              <View key={proof.id} className="rounded-md bg-om-surface px-3 py-2">
                <View className="flex-row items-start gap-3">
                  <Text numberOfLines={1} className="flex-1 font-medium text-sm">
                    {proof.original_name}
                  </Text>
                  <Text className="text-xs text-muted-foreground">
                    {proof.status === 'pending' ? 'Menunggu verifikasi' : statusLabel(proof.status)}
                  </Text>
                </View>
                {proof.verification_notes ? (
                  <Text className="mt-1 text-xs text-muted-foreground">
                    {proof.verification_notes}
                  </Text>
                ) : null}
              </View>
            ))}
          </View>
        ) : null}
        {order.can_upload_payment_proof ? (
          <View className={cn((order.payment_proofs?.length ?? 0) > 0 && 'mt-3')}>
            {!proofOpen ? (
              <Button variant="outline" size="sm" hitSlop={4} onPress={() => setProofOpen(true)}>
                <Text className="text-om-navy">Unggah bukti transfer</Text>
              </Button>
            ) : (
              <View className="gap-4">
                <Field
                  label="Bank pengirim"
                  value={proofBank}
                  onChangeText={setProofBank}
                  placeholder="BCA"
                  returnKeyType="next"
                  submitBehavior="submit"
                  onSubmitEditing={() => proofNameRef.current?.focus()}
                />
                <Field
                  ref={proofNameRef}
                  label="Nama pemilik rekening"
                  value={proofSenderName}
                  onChangeText={setProofSenderName}
                  returnKeyType="next"
                  submitBehavior="submit"
                  onSubmitEditing={() => proofAmountRef.current?.focus()}
                />
                <Field
                  ref={proofAmountRef}
                  label="Nominal transfer"
                  value={proofAmount}
                  onChangeText={setProofAmount}
                  keyboardType="numeric"
                />
                <View>
                  <Text className="mb-2 font-medium text-sm">
                    {Platform.OS === 'web' ? 'File bukti' : 'Foto bukti'}
                  </Text>
                  <Button
                    variant="outline"
                    disabled={busy}
                    onPress={() => void pickProofFile()}
                    className="max-w-full">
                    <Text
                      numberOfLines={1}
                      className={cn('shrink', proofFile ? 'text-foreground' : 'text-om-navy')}>
                      {proofFile?.name ??
                        (Platform.OS === 'web' ? 'Pilih file .jpg, .png atau .pdf' : 'Pilih foto')}
                    </Text>
                  </Button>
                </View>
                <View className="flex-row gap-3">
                  <Button variant="outline" onPress={() => setProofOpen(false)} className="flex-1">
                    <Text>Batal</Text>
                  </Button>
                  <Button
                    loading={busyAction === 'proof'}
                    disabled={busy}
                    onPress={() => void submitProof()}
                    className="flex-1">
                    <Text>Kirim bukti</Text>
                  </Button>
                </View>
              </View>
            )}
          </View>
        ) : null}
      </Section>
    ) : null;

  return (
    <Screen title="Detail pesanan" surface>
      {/* Swipe-back would skip the Back handling above (iOS). */}
      {fromPlaced ? <Stack.Screen options={{ gestureEnabled: false }} /> : null}
      <KeyboardAvoider>
        <ScrollView
          className="flex-1"
          // The proof and return forms sit in this list: with the keyboard up, a tap on a quantity
          // or send button must reach the button, not only close the keyboard.
          keyboardShouldPersistTaps="handled"
          keyboardDismissMode="on-drag"
          // Room for the keyboard: iOS insets the content, Android pads through the KeyboardAvoider.
          automaticallyAdjustKeyboardInsets
          contentContainerStyle={{ paddingBottom: showStickyBar ? 16 : bottomPad }}
          refreshControl={<BrandRefreshControl refreshing={refreshing} onRefresh={onRefresh} />}>
          {/* Status, then its progress */}
          <Section className="mt-0">
            <View
              accessible
              accessibilityRole="header"
              accessibilityLabel={`${stage.label}. ${stage.hint}`}
              className="flex-row gap-3">
              <Icon as={style.icon} size={20} className={cn('mt-0.5', style.fg)} />
              <View className="flex-1">
                <Text className={cn('font-semibold text-base', style.fg)}>{stage.label}</Text>
                <Text className="mt-1 text-sm text-muted-foreground">{stage.hint}</Text>
              </View>
            </View>

            {loadError ? (
              <ErrorBanner message={loadError} onRetry={() => void load()} className="mx-0 mt-4" />
            ) : null}

            {(order.breakdown?.refund_due ?? 0) > 0 ? (
              <View className="mt-4 rounded-md bg-om-surface px-3 py-3">
                <Text className="text-sm">
                  Pesanan ini dibatalkan setelah dibayar. Kami akan mengembalikan{' '}
                  {formatMoney(order.breakdown?.refund_due ?? 0, order.currency)} dan mengabarimu
                  begitu pengembaliannya kami catat.
                </Text>
              </View>
            ) : null}

            {order.unusable_payments?.length ? (
              <View className="mt-4 rounded-md bg-om-warning-soft px-3 py-3">
                <Text className="text-sm text-om-warning">
                  Kami menerima{' '}
                  {order.unusable_payments
                    .map((paid) => formatMoney(paid.amount, paid.currency))
                    .join(' dan ')}{' '}
                  yang tidak bisa dipakai untuk pesanan ini. Tim kami sedang meninjaunya dan akan
                  menghubungimu soal pengembalian dananya.
                </Text>
              </View>
            ) : null}

            {order.open_charge_until ? (
              <View className="mt-4 rounded-md bg-om-warning-soft px-3 py-3">
                <Text className="text-sm text-om-warning">
                  Jangan membayar VA atau QR lama pesanan ini. Kodenya masih bisa menerima uang
                  sampai {formatDateTime(order.open_charge_until)}.
                </Text>
              </View>
            ) : null}

            {justPaid ? (
              <View className="mt-4 flex-row gap-3 rounded-md bg-om-success-soft px-3 py-3">
                <Icon as={Check} size={16} className="mt-0.5 text-om-success" />
                <View className="flex-1">
                  <Text className="font-medium text-sm text-om-success">Pembayaran diterima</Text>
                  <Text className="text-xs text-om-success">Pesananmu sedang disiapkan.</Text>
                </View>
              </View>
            ) : null}

            {notice && !noticeDismissed && unpaid && paymentNeedsRenewal(order.payment, now) ? (
              <ErrorBanner message={notice} className="mx-0 mt-4" />
            ) : null}

            {/* A cancelled order has no progress to show: the line above says it. */}
            {stage.key === 'cancelled' ? null : (
              <View className="mt-5">
                <OrderStepper steps={orderSteps(order)} />
              </View>
            )}
          </Section>

          {/* Payment */}
          {!isPaid(order) && !isCancelled(order) && offline ? (
            <Section title="Pembayaran">
              <Text
                selectable
                className={cn(
                  'text-sm',
                  offlineNote?.copyable ? 'text-foreground' : 'text-muted-foreground'
                )}>
                {offlineNote?.text ??
                  'Pembayaran tidak dilakukan di aplikasi. Kami konfirmasi setelah pembayaran diterima.'}
              </Text>
              {offlineNote?.copyable ? (
                <View className="mt-3 items-start">
                  <CopyButton value={offlineNote.text} label="Salin instruksi" />
                </View>
              ) : null}
            </Section>
          ) : needsOnlinePayment ? (
            <Section title="Instruksi pembayaran">
              <PaymentPanel
                payment={order.payment}
                canRetry={order.can_retry_payment ?? false}
                currency={order.currency}
                onExpire={() => {
                  // The cron may already have cancelled the order: look again before offering a retry.
                  setNow(serverNow());
                  void load();
                }}
                onClosed={() => void syncPayment(true)}
              />
              {order.can_retry_payment && paymentNeedsRenewal(order.payment, now) ? (
                <Button
                  variant="outline"
                  loading={busyAction === 'retry'}
                  disabled={busy}
                  className="mt-3"
                  onPress={() => void retryPayment()}>
                  <Text className="text-om-navy">Buat pembayaran baru</Text>
                </Button>
              ) : null}
            </Section>
          ) : null}

          {unpaid ? proofSection : null}

          {/* Shipping */}
          <Section title="Info pengiriman">
            {order.shipments.length === 0 ? (
              <Text className="text-sm text-muted-foreground">
                {unpaid
                  ? 'Pengiriman diproses setelah pembayaran diterima.'
                  : 'Resi muncul setelah pesanan dikemas.'}
              </Text>
            ) : (
              order.shipments.map((shipment, index) => {
                const awb = trimmedAwb(shipment);
                const history = shipment.tracking_history ?? [];
                const expanded = Boolean(expandedTracking[shipment.id]);
                const shown = expanded ? history : history.slice(0, HISTORY_PREVIEW);
                return (
                  <View
                    key={shipment.id}
                    className={cn(index > 0 && 'mt-4 border-t border-border pt-4')}>
                    <View className="flex-row items-center gap-3">
                      <View className="size-10 items-center justify-center rounded-sm bg-om-surface">
                        <LogoImage uri={shipment.carrier_logo} fallback={Truck} />
                      </View>
                      <View className="flex-1">
                        <Text className="font-medium text-sm">
                          {courierLabel({
                            carrier_name: shipment.carrier,
                            service_name: shipment.service,
                          }) ?? 'Kurir'}
                        </Text>
                        <Text className="text-xs text-muted-foreground">
                          {statusLabel(shipment.status)}
                          {shipment.is_superseded ? ' · Dikirim ulang' : ''}
                        </Text>
                      </View>
                    </View>
                    <View className="mt-3 flex-row items-center justify-between gap-3 rounded-md bg-om-surface px-3 py-2">
                      <View className="flex-1">
                        <Text className="text-xs text-muted-foreground">Nomor resi</Text>
                        <Text
                          selectable
                          className={cn(
                            'text-sm',
                            awb ? 'font-medium text-foreground' : 'text-muted-foreground'
                          )}>
                          {awb ?? 'Belum tersedia'}
                        </Text>
                      </View>
                      {awb ? <CopyButton value={awb} label="Salin resi" /> : null}
                    </View>

                    {history.length > 0 ? (
                      <View className="mt-3">
                        {shown.map((event, eventIndex) => (
                          <View key={eventIndex} className="flex-row gap-3">
                            <View className="items-center">
                              <View
                                className={cn(
                                  'mt-1.5 size-2 rounded-full',
                                  eventIndex === 0 ? 'bg-om-navy' : 'bg-om-disabled'
                                )}
                              />
                              {eventIndex < shown.length - 1 ? (
                                <View className="w-px flex-1 bg-om-disabled" />
                              ) : null}
                            </View>
                            <View className="flex-1 pb-3">
                              <Text
                                className={cn(
                                  'text-sm',
                                  eventIndex === 0 ? 'font-medium' : 'text-muted-foreground'
                                )}>
                                {event.description}
                              </Text>
                              {(event.datetime ?? event.date) ? (
                                <Text className="text-xs text-muted-foreground">
                                  {formatDateTime((event.datetime ?? event.date) as string)}
                                </Text>
                              ) : null}
                            </View>
                          </View>
                        ))}
                        {history.length > HISTORY_PREVIEW ? (
                          <Pressable
                            accessibilityRole="button"
                            onPress={() =>
                              setExpandedTracking((current) => ({
                                ...current,
                                [shipment.id]: !expanded,
                              }))
                            }
                            className="min-h-11 justify-center active:opacity-60">
                            <Text className="font-medium text-sm text-om-navy">
                              {expanded
                                ? 'Tampilkan lebih sedikit'
                                : `Lihat semua riwayat (${history.length})`}
                            </Text>
                          </Pressable>
                        ) : null}
                      </View>
                    ) : null}

                    {canTrackShipment(shipment) ? (
                      <Button
                        variant="outline"
                        size="sm"
                        hitSlop={4}
                        loading={busyAction === `track-${shipment.id}`}
                        disabled={busy}
                        className={cn(history.length > 0 ? 'mt-1' : 'mt-3')}
                        onPress={() => void trackShipment(shipment.id)}>
                        <Text className="text-om-navy">Perbarui pelacakan</Text>
                      </Button>
                    ) : null}
                  </View>
                );
              })
            )}

            {order.shipping_address ? (
              <View className="mt-4 flex-row gap-3 border-t border-border pt-4">
                <Icon as={MapPin} size={16} className="mt-0.5 text-muted-foreground" />
                <View className="flex-1">
                  <Text className="font-medium text-sm">
                    {order.shipping_address.name}
                    {order.shipping_address.phone ? (
                      <Text className="font-normal text-sm text-muted-foreground">
                        {' '}
                        · {order.shipping_address.phone}
                      </Text>
                    ) : null}
                  </Text>
                  <Text className="mt-1 text-sm text-foreground">
                    {streetLine(order.shipping_address)}
                    {order.shipping_address.area ? `, ${order.shipping_address.area}` : ''}
                  </Text>
                </View>
              </View>
            ) : null}
          </Section>

          {/* Items */}
          <Section title="Barang">
            {order.items.map((item, index) => {
              const contents = bundleLines(item.bundle_items);
              const row = (
                <View className="flex-row gap-3">
                  <ProductImage uri={mediaUrl(item.thumbnail)} width={64} height={64} radius={8} />
                  <View className="min-w-0 flex-1">
                    <Text className="text-sm" numberOfLines={2}>
                      {item.name}
                    </Text>
                    <Text
                      style={{ fontVariant: ['tabular-nums'] }}
                      className="mt-1 text-xs text-muted-foreground">
                      {item.quantity} × {formatMoney(item.unit_price, order.currency)}
                    </Text>
                    {contents.length > 0 ? (
                      <View className="mt-2 gap-0.5">
                        <Text className="font-medium text-xs text-muted-foreground">
                          Isi per paket
                        </Text>
                        {contents.map((line, lineIndex) => (
                          <Text key={`${line}-${lineIndex}`} className="text-xs text-foreground">
                            {line}
                          </Text>
                        ))}
                      </View>
                    ) : null}
                  </View>
                  <Text style={{ fontVariant: ['tabular-nums'] }} className="font-semibold text-sm">
                    {formatMoney(item.unit_price * item.quantity, order.currency)}
                  </Text>
                </View>
              );
              const slug = item.slug;
              return (
                <View key={`${item.name}-${index}`} className={cn(index > 0 && 'mt-4')}>
                  {slug ? (
                    <Link href={`/product/${slug}`} asChild>
                      <Pressable
                        accessibilityRole="link"
                        accessibilityLabel={[
                          `${item.name}, ${item.quantity} barang`,
                          bundleSpeech(contents),
                        ]
                          .filter(Boolean)
                          .join(', ')}
                        android_ripple={ripple.row}
                        className="active:opacity-80">
                        {row}
                      </Pressable>
                    </Link>
                  ) : (
                    row
                  )}
                  {slug && reviewable ? (
                    Boolean(item.reviewed || reviewed[slug]) ? (
                      <View className="mt-2 min-h-9 flex-row items-center justify-end gap-1">
                        <Icon as={Check} size={16} className="text-om-success" />
                        <Text className="font-medium text-xs text-om-success">Sudah diulas</Text>
                      </View>
                    ) : (
                      <View className="mt-2 items-end">
                        <Button
                          variant="outline"
                          size="sm"
                          hitSlop={4}
                          accessibilityLabel={`Tulis ulasan untuk ${item.name}`}
                          onPress={() =>
                            openReview({ slug, name: item.name, thumbnail: item.thumbnail })
                          }>
                          <Text className="text-om-navy">Tulis ulasan</Text>
                        </Button>
                      </View>
                    )
                  ) : null}
                </View>
              );
            })}
          </Section>

          {/* Payment breakdown */}
          <Section title="Rincian pembayaran">
            {order.payment_method ? (
              <SummaryRow label="Metode pembayaran" value={order.payment_method} />
            ) : null}
            <SummaryRow
              label={`Total harga (${order.items.reduce((sum, item) => sum + item.quantity, 0)} barang)`}
              value={formatMoney(
                order.breakdown?.subtotal ?? order.totals?.subtotal ?? order.amount,
                order.currency
              )}
            />
            {order.breakdown ? (
              <>
                <SummaryRow
                  label="Ongkos kirim"
                  value={formatMoney(order.breakdown.shipping, order.currency)}
                />
                {order.breakdown.discount > 0 ? (
                  <SummaryRow
                    label="Diskon kupon"
                    value={`−${formatMoney(order.breakdown.discount, order.currency)}`}
                    valueClassName="text-om-success"
                  />
                ) : null}
                {order.breakdown.tax > 0 ? (
                  <SummaryRow
                    label={order.breakdown.tax_inclusive ? 'Pajak (termasuk PPN)' : 'Pajak'}
                    value={formatMoney(order.breakdown.tax, order.currency)}
                  />
                ) : null}
              </>
            ) : (
              <>
                {order.totals ? (
                  <SummaryRow
                    label="Ongkos kirim"
                    value={formatMoney(order.totals.shipping, order.currency)}
                  />
                ) : null}
                {order.totals && order.totals.adjustment !== 0 ? (
                  <SummaryRow
                    label={order.totals.adjustment < 0 ? 'Diskon' : 'Biaya lainnya'}
                    value={`${order.totals.adjustment < 0 ? '−' : ''}${formatMoney(Math.abs(order.totals.adjustment), order.currency)}`}
                    valueClassName={order.totals.adjustment < 0 ? 'text-om-success' : undefined}
                  />
                ) : null}
              </>
            )}
            <SummaryRow
              label="Total belanja"
              value={formatMoney(order.amount, order.currency)}
              strong
            />
            {/* Money sent back comes after what was paid: the lines above add up to the total. */}
            {(order.breakdown?.refunded ?? 0) > 0 ? (
              <>
                <SummaryRow
                  label="Sudah dikembalikan"
                  value={`−${formatMoney(order.breakdown?.refunded ?? 0, order.currency)}`}
                />
                {paidAfterRefund !== null ? (
                  <SummaryRow
                    label="Dibayar setelah dikembalikan"
                    value={formatMoney(paidAfterRefund, order.currency)}
                  />
                ) : null}
              </>
            ) : null}
            {(order.breakdown?.refund_due ?? 0) > 0 ? (
              <SummaryRow
                label="Akan kami kembalikan"
                value={formatMoney(order.breakdown?.refund_due ?? 0, order.currency)}
              />
            ) : null}
          </Section>

          {unpaid ? null : proofSection}

          {order.can_request_return || (order.return_requests?.length ?? 0) > 0 ? (
            <Section title="Retur dan garansi">
              {(order.return_requests?.length ?? 0) > 0 ? (
                <View className="gap-2">
                  {order.return_requests!.map((ret) => (
                    <View key={ret.id} className="rounded-md bg-om-surface px-3 py-2">
                      <View className="flex-row items-start gap-3">
                        <Text className="flex-1 font-medium text-sm">
                          Retur #{ret.id} · {ret.reason}
                        </Text>
                        <Text className="text-xs text-muted-foreground">
                          {statusLabel(ret.status)}
                        </Text>
                      </View>
                      {ret.resolution_notes ? (
                        <Text className="mt-1 text-xs text-muted-foreground">
                          {ret.resolution_notes}
                        </Text>
                      ) : null}
                    </View>
                  ))}
                </View>
              ) : null}
              {order.can_request_return ? (
                <View className={cn((order.return_requests?.length ?? 0) > 0 && 'mt-3')}>
                  {!returnOpen ? (
                    <Button
                      variant="outline"
                      size="sm"
                      hitSlop={4}
                      onPress={() => {
                        setError(null);
                        setReturnOpen(true);
                      }}>
                      <Text className="text-om-navy">Ajukan retur</Text>
                    </Button>
                  ) : (
                    <View className="gap-5">
                      <View>
                        <Text className="mb-2 font-medium text-sm">Alasan</Text>
                        <View accessibilityRole="radiogroup" className="flex-row flex-wrap gap-2">
                          {RETURN_REASONS.map((opt) => {
                            const selected = returnReason === opt;
                            return (
                              <Pressable
                                key={opt}
                                accessibilityRole="radio"
                                accessibilityState={{ checked: selected }}
                                hitSlop={4}
                                onPress={() => setReturnReason(opt)}
                                className={cn(
                                  'min-h-9 justify-center rounded-full border px-3',
                                  selected
                                    ? 'border-om-navy bg-om-navy-soft'
                                    : 'border-input bg-white active:bg-accent'
                                )}>
                                <Text
                                  className={cn(
                                    'text-sm',
                                    selected ? 'font-medium text-om-navy' : 'text-foreground'
                                  )}>
                                  {opt}
                                </Text>
                              </Pressable>
                            );
                          })}
                        </View>
                      </View>
                      <Field
                        label="Keterangan"
                        value={returnDescription}
                        onChangeText={setReturnDescription}
                        multiline
                        placeholder="Jelaskan kondisi barang yang diterima"
                      />
                      <View>
                        <Text className="mb-1 font-medium text-sm">Jumlah barang</Text>
                        {order.items
                          // A line returned in full already has nothing left to offer.
                          .filter((item) => item.id && returnableQuantity(item) > 0)
                          .map((item) => {
                            const max = returnableQuantity(item);
                            const qty = returnQuantity(item, returnQuantities[item.id as number]);
                            return (
                              <View key={item.id} className="flex-row items-center gap-3 py-2">
                                <View className="min-w-0 flex-1">
                                  <Text className="text-sm" numberOfLines={1}>
                                    {item.name}
                                  </Text>
                                  <Text className="text-xs text-muted-foreground">Maks {max}</Text>
                                </View>
                                <QtyStepper
                                  size="sm"
                                  value={qty}
                                  min={0}
                                  max={max}
                                  itemLabel={`retur ${item.name}`}
                                  onChange={(next) =>
                                    setReturnQuantities((prev) => ({
                                      ...prev,
                                      [item.id as number]: Math.min(max, Math.max(0, next)),
                                    }))
                                  }
                                />
                              </View>
                            );
                          })}
                      </View>
                      {Platform.OS !== 'web' ? (
                        <View>
                          <Text className="font-medium text-sm">Foto bukti (opsional)</Text>
                          <Text className="mt-1 text-xs text-muted-foreground">
                            Maks {RETURN_EVIDENCE_MAX_FILES} foto, 5 MB per foto
                          </Text>
                          {returnPhotos.length > 0 ? (
                            <View className="mt-3 flex-row flex-wrap gap-3">
                              {returnPhotos.map((photo, index) => (
                                <View key={photo.uri} className="relative">
                                  <Image
                                    source={{ uri: photo.uri }}
                                    contentFit="cover"
                                    accessibilityLabel={`Foto bukti ${index + 1}`}
                                    style={{ width: 64, height: 64, borderRadius: 8 }}
                                  />
                                  <Pressable
                                    accessibilityRole="button"
                                    accessibilityLabel={`Hapus foto bukti ${index + 1}`}
                                    hitSlop={10}
                                    onPress={() =>
                                      setReturnPhotos((current) =>
                                        current.filter((item) => item.uri !== photo.uri)
                                      )
                                    }
                                    className="absolute -right-2 -top-2 h-6 w-6 items-center justify-center rounded-full bg-foreground">
                                    <Icon as={X} size={12} className="text-white" />
                                  </Pressable>
                                </View>
                              ))}
                            </View>
                          ) : null}
                          {returnPhotos.length < RETURN_EVIDENCE_MAX_FILES ? (
                            <View className="mt-3 flex-row gap-3">
                              <Button
                                variant="outline"
                                size="sm"
                                hitSlop={4}
                                disabled={busy}
                                onPress={() => void addReturnPhotos('camera')}
                                className="flex-1">
                                <Text className="text-om-navy">Ambil foto</Text>
                              </Button>
                              <Button
                                variant="outline"
                                size="sm"
                                hitSlop={4}
                                disabled={busy}
                                onPress={() => void addReturnPhotos('library')}
                                className="flex-1">
                                <Text className="text-om-navy">Pilih dari galeri</Text>
                              </Button>
                            </View>
                          ) : null}
                        </View>
                      ) : null}
                      <View className="flex-row gap-3">
                        <Button
                          variant="outline"
                          onPress={() => {
                            // A refusal of this form is shown in the bar below: it goes with it.
                            setError(null);
                            setReturnOpen(false);
                          }}
                          className="flex-1">
                          <Text>Batal</Text>
                        </Button>
                        <Button
                          loading={busyAction === 'return'}
                          disabled={busy}
                          onPress={() => void submitReturnRequest()}
                          className="flex-1">
                          <Text>Kirim pengajuan</Text>
                        </Button>
                      </View>
                    </View>
                  )}
                </View>
              ) : null}
            </Section>
          ) : null}

          {/* Order info */}
          <Section title="Info pesanan">
            <View className="flex-row items-center justify-between gap-3 py-1">
              <View className="min-w-0 flex-1">
                <Text className="text-xs text-muted-foreground">No. pesanan</Text>
                <Text
                  selectable
                  style={{ fontVariant: ['tabular-nums'] }}
                  className="font-medium text-sm">
                  {order.number}
                </Text>
              </View>
              <CopyButton value={order.number} label="Salin nomor" />
            </View>
            <SummaryRow
              label="Tanggal pembelian"
              value={formatDateTime(order.created_at) || formatDate(order.created_at)}
            />
            {order.invoice_url && order.invoice_number ? (
              <SummaryRow label="No. invoice" value={order.invoice_number} />
            ) : null}
            {order.invoice_url ? (
              <Button
                variant="outline"
                size="sm"
                hitSlop={4}
                onPress={openInvoice}
                className="mt-3">
                <Text className="text-om-navy">Lihat atau cetak invoice</Text>
              </Button>
            ) : null}
          </Section>

          {HAS_SUPPORT_CHANNEL ? (
            <Section flush className="py-0">
              <MenuRow
                icon={Headset}
                label="Butuh bantuan?"
                hint="Hubungi OceanMall tentang pesanan ini"
                onPress={() => void askForHelp()}
                last
              />
            </Section>
          ) : null}
        </ScrollView>
      </KeyboardAvoider>

      {showStickyBar ? (
        <StickyBar>
          {error ? <ErrorBanner message={error} className="mx-0 mb-3 mt-0" /> : null}
          {needsOnlinePayment ? (
            <Button
              loading={busyAction === 'sync'}
              disabled={busy}
              onPress={() => void syncPayment()}>
              <Text>Cek status pembayaran</Text>
            </Button>
          ) : canConfirm ? (
            <Button loading={busyAction === 'confirm'} disabled={busy} onPress={confirmReceived}>
              <Text>Pesanan diterima</Text>
            </Button>
          ) : stage.key === 'completed' && firstSlug ? (
            <Button onPress={() => router.push(`/product/${firstSlug}`)}>
              <Text>Beli lagi</Text>
            </Button>
          ) : null}
          {order.can_cancel ? (
            // Second to the main action: a quiet text button under it, an outline one on its own.
            <Button
              variant={hasMainAction ? 'ghost' : 'outline'}
              loading={busyAction === 'cancel'}
              disabled={busy}
              onPress={cancelOrder}
              className={cn(hasMainAction && 'mt-1')}>
              <Text className="text-om-sale-text">Batalkan pesanan</Text>
            </Button>
          ) : null}
        </StickyBar>
      ) : null}

      <ReviewSheet
        visible={reviewOpen}
        target={reviewing}
        orderNumber={order.number}
        onClose={() => setReviewOpen(false)}
        onSubmitted={onReviewed}
        toastBottomOffset={BAR_OFFSET}
      />
    </Screen>
  );
}
