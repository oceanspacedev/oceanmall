import { Countdown } from '@/components/countdown';
import { CopyButton } from '@/components/shop';
import {
  Accordion,
  AccordionContent,
  AccordionItem,
  AccordionTrigger,
} from '@/components/ui/accordion';
import { Button } from '@/components/ui/button';
import { Icon } from '@/components/ui/icon';
import { Text } from '@/components/ui/text';
import type { PaymentInstructions } from '@/lib/api';
import { openPaymentPage } from '@/lib/browser';
import { useCountdown } from '@/lib/countdown';
import { formatDateTime, formatMoney, paymentTypeLabel } from '@/lib/format';
import { expiredPaymentMessage } from '@/lib/order-helpers';
import { guideFor, qrisGuide, type PaymentGuide } from '@/lib/payment-guides';
import { qrisFileName, qrisMerchantName } from '@/lib/qris';
import { toast } from '@/lib/toast';
import { cn } from '@/lib/utils';
import { File, Paths } from 'expo-file-system';
import * as Sharing from 'expo-sharing';
import { Clock, Download, ExternalLink } from 'lucide-react-native';
import { useRef, useState } from 'react';
import { Platform, View } from 'react-native';
import QRCode from 'react-native-qrcode-svg';

type QrSnapshot = { toDataURL: (callback: (base64: string) => void) => void };

/**
 * Where and how to pay: the live countdown to the deadline, the virtual account number or QR
 * code with copy buttons, per-bank "cara bayar" steps and the gateway page.
 *
 * - `onExpire` runs once when the deadline passes while the panel is on screen. The panel itself
 *   flips to the expired strip (and stops showing a number or QR that no longer works) without a
 *   reload.
 * - `onClosed` runs when the payment sheet was dismissed (iOS reports it; on Android the screen
 *   refreshes when the app returns to the foreground instead).
 * - `compact` is for the order-placed screen, which shows the deadline and the amount in its own
 *   header: it hides the expiry row, the amount row and the how-to steps.
 */
export function PaymentPanel({
  payment,
  onExpire,
  onClosed,
  compact = false,
  canRetry = true,
  currency = 'IDR',
}: {
  payment?: PaymentInstructions | null;
  onExpire?: () => void;
  onClosed?: () => void;
  compact?: boolean;
  canRetry?: boolean;
  currency?: string;
}) {
  // Hooks first: the early return below must not change how many run.
  const countdown = useCountdown(compact ? null : payment?.expiry_date, onExpire);
  const [opening, setOpening] = useState(false);
  const [savingQr, setSavingQr] = useState(false);
  const qrRef = useRef<QrSnapshot | null>(null);

  if (!payment) {
    return (
      <Text className="text-[13px] text-muted-foreground">
        {canRetry
          ? 'Instruksi pembayaran belum tersedia. Tekan "Buat pembayaran baru".'
          : 'Instruksi pembayaran tidak tersedia untuk pesanan ini.'}
      </Text>
    );
  }

  const qris = payment.qris_string?.trim() ?? '';
  const va = payment.virtual_account_number?.trim() ?? '';
  const paymentUrl = payment.payment_url?.trim() ?? '';
  const merchant = qrisMerchantName(qris);
  const expired = countdown?.expired ?? false;
  const guides: PaymentGuide[] =
    qris !== '' ? [qrisGuide()] : va !== '' ? guideFor(payment.bank_code, va) : [];

  async function openPage() {
    if (opening) {
      return;
    }
    setOpening(true);
    try {
      const result = await openPaymentPage(paymentUrl);
      if (result === 'closed') {
        onClosed?.();
      }
    } catch {
      toast.show({ tone: 'error', message: 'Halaman bayar belum bisa dibuka. Coba lagi, ya.' });
    } finally {
      setOpening(false);
    }
  }

  // The PNG goes to the share sheet, not straight to the gallery: the app declares no gallery
  // permission (Android blocks the storage ones), and the sheet's "Simpan gambar" / Files / chat
  // targets save it without the app asking for photo access.
  async function saveQr() {
    const svg = qrRef.current;
    if (savingQr || !svg) {
      return;
    }
    setSavingQr(true);
    try {
      const base64 = await new Promise<string>((resolve) => svg.toDataURL(resolve));
      const file = new File(Paths.cache, qrisFileName(payment?.payment_id));
      file.create({ overwrite: true });
      file.write(base64, { encoding: 'base64' });
      await Sharing.shareAsync(file.uri, {
        mimeType: 'image/png',
        UTI: 'public.png',
        dialogTitle: 'Simpan QRIS',
      });
    } catch {
      toast.show({ tone: 'error', message: 'QRIS belum bisa disimpan. Coba lagi, ya.' });
    } finally {
      setSavingQr(false);
    }
  }

  if (expired) {
    return (
      <View
        accessibilityRole="alert"
        className="flex-row items-center gap-2 rounded-lg bg-om-sale-soft px-3 py-2.5">
        <Icon as={Clock} size={16} strokeWidth={1.5} className="text-om-sale" />
        <Text className="flex-1 text-[12px] leading-4 text-om-sale-text">
          {expiredPaymentMessage(canRetry, 'panel')}
        </Text>
      </View>
    );
  }

  return (
    <View>
      {countdown && !compact ? (
        <View
          className={cn(
            'mb-4 rounded-lg px-3 py-2.5',
            countdown.urgent ? 'bg-om-sale-soft' : 'bg-om-surface'
          )}>
          <View className="flex-row items-center gap-2">
            <Icon
              as={Clock}
              size={16}
              strokeWidth={1.5}
              className={countdown.urgent ? 'text-om-sale-text' : 'text-muted-foreground'}
            />
            <Text
              className={cn(
                'flex-1 text-[12px] font-medium',
                countdown.urgent ? 'text-om-sale-text' : 'text-muted-foreground'
              )}>
              Bayar dalam
            </Text>
            <Countdown state={countdown} />
          </View>
          {payment.expiry_date ? (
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

      <Text className="text-[12px] text-muted-foreground">
        {payment.bank_code ? `Bank ${payment.bank_code} · ` : ''}
        {paymentTypeLabel(payment.payment_type)}
      </Text>

      {va !== '' ? (
        <View className="mt-2 rounded-lg border border-border bg-om-surface p-4">
          {/* The copy button sits on the label row so the number gets the full width, and the
              number shrinks instead of wrapping mid-digit (360dp phones, larger font sizes). */}
          <View className="flex-row items-center justify-between gap-2">
            <Text className="flex-1 text-[12px] text-muted-foreground">Nomor virtual account</Text>
            <CopyButton value={va} label="Salin nomor" />
          </View>
          <Text
            selectable
            numberOfLines={1}
            adjustsFontSizeToFit
            minimumFontScale={0.7}
            maxFontSizeMultiplier={1.3}
            style={{ fontVariant: ['tabular-nums'] }}
            className="mt-1.5 text-[20px] font-semibold tracking-wide text-foreground">
            {va}
          </Text>
        </View>
      ) : null}

      {payment.amount && !compact && qris === '' ? (
        <View className="mt-3 flex-row items-center justify-between rounded-lg border border-border bg-om-surface p-4">
          <View>
            <Text className="text-[12px] text-muted-foreground">Total pembayaran</Text>
            <Text
              style={{ fontVariant: ['tabular-nums'] }}
              className="mt-0.5 text-[18px] font-semibold text-om-navy">
              {formatMoney(payment.amount, currency)}
            </Text>
          </View>
          <CopyButton value={String(payment.amount)} label="Salin nominal" />
        </View>
      ) : null}

      {qris !== '' ? (
        <View className="mt-3 items-center rounded-lg border border-border bg-om-surface p-4">
          {merchant ? (
            <Text className="mb-3 text-center text-[14px] font-semibold text-foreground">
              {merchant}
            </Text>
          ) : null}
          <View
            accessible
            accessibilityRole="image"
            accessibilityLabel={merchant ? `Kode QRIS ${merchant}` : 'Kode QRIS'}
            className="rounded-lg border border-border bg-white p-3">
            {/* The quiet zone keeps the saved PNG scannable on its own. */}
            <QRCode
              value={qris}
              size={180}
              quietZone={8}
              getRef={(ref: QrSnapshot | null) => {
                qrRef.current = ref;
              }}
            />
          </View>
          {payment.amount && !compact ? (
            <Text
              style={{ fontVariant: ['tabular-nums'] }}
              className="mt-3 text-[18px] font-semibold text-om-navy">
              {formatMoney(payment.amount, currency)}
            </Text>
          ) : null}
          <Text className="mt-3 text-center text-[12px] leading-4 text-muted-foreground">
            Scan QRIS dari aplikasi m-banking atau e-wallet kamu.
          </Text>
          {Platform.OS !== 'web' ? (
            <Button
              variant="outline"
              loading={savingQr}
              className="mt-3 min-h-11 rounded-lg border-om-navy"
              onPress={() => void saveQr()}>
              <Icon as={Download} size={16} strokeWidth={1.5} className="text-om-navy" />
              <Text className="font-semibold text-om-navy">Simpan QRIS</Text>
            </Button>
          ) : null}
        </View>
      ) : null}

      {!compact && guides.length > 0 ? (
        <View className="mt-4 border-t border-dashed border-border pt-4">
          <Text role="heading" aria-level={3} className="text-[13px] font-semibold">
            Cara bayar
          </Text>
          <Accordion type="single" collapsible defaultValue={guides[0].title} className="mt-1">
            {guides.map((guide) => (
              <AccordionItem key={guide.title} value={guide.title}>
                <AccordionTrigger>
                  <Text className="flex-1 text-[13px] font-semibold">{guide.title}</Text>
                </AccordionTrigger>
                <AccordionContent>
                  <View className="gap-2">
                    {guide.steps.map((step, index) => (
                      <View key={index} className="flex-row gap-2">
                        <Text className="w-5 text-[12px] leading-5 text-muted-foreground">
                          {index + 1}.
                        </Text>
                        <Text className="flex-1 text-[13px] leading-5 text-foreground">{step}</Text>
                      </View>
                    ))}
                  </View>
                </AccordionContent>
              </AccordionItem>
            ))}
          </Accordion>
          <Text className="mt-2 text-[12px] leading-4 text-muted-foreground">
            Status pesanan diperbarui otomatis setelah kamu membayar.
          </Text>
        </View>
      ) : null}

      {paymentUrl !== '' ? (
        <Button
          variant="outline"
          loading={opening}
          className="mt-3 min-h-11 rounded-lg border-om-navy"
          onPress={() => void openPage()}>
          <Icon as={ExternalLink} size={16} strokeWidth={1.5} className="text-om-navy" />
          <Text className="font-semibold text-om-navy">Buka halaman bayar</Text>
        </Button>
      ) : null}
    </View>
  );
}
