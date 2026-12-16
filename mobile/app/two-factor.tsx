import { EmptyState } from '@/components/empty-state';
import { ErrorBanner } from '@/components/error-banner';
import { Field, FormScroll } from '@/components/field';
import { LoginPrompt } from '@/components/login-prompt';
import { PasswordField } from '@/components/password-field';
import { Screen } from '@/components/screen';
import { CopyButton } from '@/components/shop';
import { SectionSkeleton } from '@/components/skeletons';
import { Button } from '@/components/ui/button';
import { Icon } from '@/components/ui/icon';
import { Text } from '@/components/ui/text';
import { announce } from '@/lib/a11y';
import {
  apiFieldErrors,
  confirmTwoFactor,
  disableTwoFactor,
  enableTwoFactor,
  errorMessage,
  fetchRecoveryCodes,
  fetchTwoFactorStatus,
  regenerateRecoveryCodes,
  type TwoFactorSetup,
  type TwoFactorStatus,
} from '@/lib/api';
import { useAuth } from '@/lib/auth';
import { formatDate } from '@/lib/format';
import { COLORS } from '@/lib/theme';
import { toast } from '@/lib/toast';
import * as Clipboard from 'expo-clipboard';
import { Check, Copy, ExternalLink, RefreshCw, ShieldCheck } from 'lucide-react-native';
import { useCallback, useEffect, useState } from 'react';
import { Keyboard, Linking, View } from 'react-native';
import QRCode from 'react-native-qrcode-svg';

/** Groups a Base32 setup key into readable 4-character blocks ("ABCD EFGH ..."). */
function formatSecret(secret: string): string {
  return secret
    .replace(/\s+/g, '')
    .toUpperCase()
    .replace(/(.{4})(?=.)/g, '$1 ');
}

type PasswordAction = 'view-codes' | 'regen-codes' | 'disable' | 'cancel-pending' | null;

export default function TwoFactorScreen() {
  const { user, refresh: refreshAuth } = useAuth();
  const [status, setStatus] = useState<TwoFactorStatus | null>(null);
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState<string | null>(null);

  const [enablePassword, setEnablePassword] = useState('');
  const [enablePasswordError, setEnablePasswordError] = useState<string | null>(null);
  const [setup, setSetup] = useState<TwoFactorSetup | null>(null);
  const [otp, setOtp] = useState('');
  const [otpError, setOtpError] = useState<string | null>(null);

  const [recoveryCodes, setRecoveryCodes] = useState<string[] | null>(null);
  const [copiedAll, setCopiedAll] = useState(false);
  const [activeAction, setActiveAction] = useState<PasswordAction>(null);
  const [actionPassword, setActionPassword] = useState('');
  const [actionPasswordError, setActionPasswordError] = useState<string | null>(null);

  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const load = useCallback(async () => {
    if (!user) {
      setLoading(false);
      return;
    }
    setLoadError(null);
    try {
      const data = await fetchTwoFactorStatus();
      setStatus(data);
    } catch (e) {
      setLoadError(errorMessage(e, 'Status 2FA belum bisa dimuat'));
    } finally {
      setLoading(false);
    }
  }, [user]);

  useEffect(() => {
    void load();
  }, [load]);

  function openPasswordAction(action: PasswordAction) {
    setActiveAction(action);
    setActionPassword('');
    setActionPasswordError(null);
    setError(null);
  }

  async function handleStartSetup() {
    if (busy || enablePassword.length === 0) {
      return;
    }
    Keyboard.dismiss();
    setBusy(true);
    setError(null);
    setEnablePasswordError(null);
    try {
      const data = await enableTwoFactor(enablePassword);
      setSetup(data);
      setStatus({
        enabled: data.enabled,
        pending: data.pending,
        confirmed_at: data.confirmed_at,
        recovery_codes_remaining: data.recovery_codes_remaining,
      });
      setEnablePassword('');
      setOtp('');
      setOtpError(null);
      void refreshAuth().catch(() => undefined);
    } catch (e) {
      const fields = apiFieldErrors(e);
      const pwErr = fields.current_password?.join(' ') ?? null;
      setEnablePasswordError(pwErr);
      setError(pwErr ? null : errorMessage(e, 'Gagal memulai pengaturan 2FA'));
    } finally {
      setBusy(false);
    }
  }

  async function handleConfirmSetup() {
    const clean = otp.replace(/\D/g, '');
    if (busy || clean.length !== 6) {
      return;
    }
    Keyboard.dismiss();
    setBusy(true);
    setError(null);
    setOtpError(null);
    try {
      const data = await confirmTwoFactor(clean);
      setStatus({
        enabled: data.enabled,
        pending: data.pending,
        confirmed_at: data.confirmed_at,
        recovery_codes_remaining: data.recovery_codes_remaining,
      });
      setSetup(null);
      setOtp('');
      setRecoveryCodes(data.recovery_codes);
      toast.show({ tone: 'success', message: 'Verifikasi dua langkah diaktifkan' });
      void refreshAuth().catch(() => undefined);
    } catch (e) {
      const fields = apiFieldErrors(e);
      const codeErr = fields.code?.join(' ') ?? null;
      setOtpError(codeErr);
      setError(codeErr ? null : errorMessage(e, 'Kode verifikasi tidak valid'));
    } finally {
      setBusy(false);
    }
  }

  async function handlePasswordAction() {
    if (busy || !activeAction || actionPassword.length === 0) {
      return;
    }
    Keyboard.dismiss();
    setBusy(true);
    setError(null);
    setActionPasswordError(null);
    try {
      if (activeAction === 'view-codes') {
        const codes = await fetchRecoveryCodes(actionPassword);
        setRecoveryCodes(codes);
        setActiveAction(null);
      } else if (activeAction === 'regen-codes') {
        const codes = await regenerateRecoveryCodes(actionPassword);
        setRecoveryCodes(codes);
        setStatus((current) =>
          current ? { ...current, recovery_codes_remaining: codes.length } : current
        );
        setActiveAction(null);
        toast.show({ tone: 'success', message: 'Kode pemulihan baru dibuat' });
      } else if (activeAction === 'disable' || activeAction === 'cancel-pending') {
        const next = await disableTwoFactor(actionPassword);
        setStatus(next);
        setSetup(null);
        setRecoveryCodes(null);
        setActiveAction(null);
        toast.show({
          tone: 'info',
          message:
            activeAction === 'disable'
              ? 'Verifikasi dua langkah dinonaktifkan'
              : 'Pengaturan 2FA dibatalkan',
        });
        void refreshAuth().catch(() => undefined);
      }
      setActionPassword('');
    } catch (e) {
      const fields = apiFieldErrors(e);
      const pwErr = fields.current_password?.join(' ') ?? null;
      setActionPasswordError(pwErr);
      setError(pwErr ? null : errorMessage(e, 'Gagal memverifikasi kata sandi'));
    } finally {
      setBusy(false);
    }
  }

  async function openAuthenticatorApp(otpauthUrl: string) {
    try {
      await Linking.openURL(otpauthUrl);
    } catch {
      toast.show({
        tone: 'info',
        message: 'Aplikasi autentikator tidak ditemukan. Salin kunci secara manual',
      });
    }
  }

  if (!user) {
    return (
      <Screen title="Verifikasi dua langkah">
        <LoginPrompt
          icon={ShieldCheck}
          title="Masuk untuk atur 2FA"
          body="Tambahkan kode autentikator untuk masuk ke akun."
          redirect="/two-factor"
        />
      </Screen>
    );
  }

  if (loading) {
    return (
      <Screen
        title="Verifikasi dua langkah"
        surface
        loading={
          <>
            <SectionSkeleton />
            <SectionSkeleton />
          </>
        }
      />
    );
  }

  if (loadError && !status) {
    return (
      <Screen title="Verifikasi dua langkah">
        <EmptyState
          tone="error"
          title="Pengaturan 2FA belum bisa dimuat"
          message={loadError}
          actionLabel="Coba lagi"
          onAction={() => {
            setLoading(true);
            void load();
          }}
        />
      </Screen>
    );
  }

  const enabled = Boolean(status?.enabled);
  const pending = Boolean(status?.pending);
  const cleanOtp = otp.replace(/\D/g, '');

  return (
    <Screen title="Verifikasi dua langkah" surface>
      <FormScroll>
        {error ? <ErrorBanner message={error} className="mx-3 mb-0 mt-3" /> : null}

        {/* Setup flow: QR + manual key + 6-digit confirmation */}
        {setup && !enabled ? (
          <View className="gap-3 px-3 pt-3">
            <View className="rounded-lg border border-border bg-white p-4">
              <Text role="heading" aria-level={2} className="text-[15px] font-semibold">
                1. Pindai kode QR
              </Text>
              <Text className="mt-1 text-[13px] leading-5 text-muted-foreground">
                Buka Google Authenticator, Authy, atau 1Password lalu pindai kode di bawah
              </Text>

              <View className="my-4 items-center">
                <View className="rounded-md border border-border bg-white p-3">
                  <QRCode
                    value={setup.otpauth_url}
                    size={172}
                    color={COLORS.navy}
                    backgroundColor={COLORS.white}
                  />
                </View>
              </View>

              <Button
                variant="outline"
                onPress={() => void openAuthenticatorApp(setup.otpauth_url)}
                className="min-h-10 rounded-md border-border">
                <Icon as={ExternalLink} size={15} strokeWidth={1.6} className="text-om-navy" />
                <Text className="text-[13px] font-medium text-om-navy">
                  Buka aplikasi autentikator
                </Text>
              </Button>

              <View className="mt-3 flex-row items-center justify-between gap-2 rounded-md border border-border bg-om-surface px-3 py-2.5">
                <View className="min-w-0 flex-1">
                  <Text className="text-[12px] text-muted-foreground">Kunci manual</Text>
                  <Text
                    selectable
                    className="mt-0.5 font-mono text-[13px] font-medium text-foreground">
                    {formatSecret(setup.secret)}
                  </Text>
                </View>
                <CopyButton value={setup.secret} label="Salin" />
              </View>
            </View>

            <View className="rounded-lg border border-border bg-white p-4">
              <Text role="heading" aria-level={2} className="text-[15px] font-semibold">
                2. Konfirmasi kode
              </Text>
              <Text className="mb-3 mt-1 text-[13px] leading-5 text-muted-foreground">
                Masukkan 6 digit kode yang tampil di aplikasi autentikator
              </Text>

              <Field
                label="Kode 6 digit"
                value={otp}
                onChangeText={(value) => {
                  setOtp(value.replace(/[^\d\s]/g, '').slice(0, 7));
                  setOtpError(null);
                  setError(null);
                }}
                error={otpError}
                keyboardType="number-pad"
                autoComplete="one-time-code"
                textContentType="oneTimeCode"
                placeholder="000000"
                returnKeyType="done"
                onSubmitEditing={() => void handleConfirmSetup()}
                style={{ fontVariant: ['tabular-nums'] }}
                className="text-center font-mono text-[18px] font-medium tracking-[4px]"
              />

              <Button
                disabled={cleanOtp.length !== 6}
                loading={busy}
                onPress={() => void handleConfirmSetup()}
                className="mt-4 min-h-11 rounded-md">
                <Text className="text-[14px] font-medium">Konfirmasi & aktifkan</Text>
              </Button>

              <Button
                variant="ghost"
                disabled={busy}
                onPress={() => {
                  setSetup(null);
                  setOtp('');
                  setOtpError(null);
                  setError(null);
                }}
                className="mt-1 min-h-10 rounded-md">
                <Text className="text-[13px] font-medium text-muted-foreground">Batal</Text>
              </Button>
            </View>
          </View>
        ) : enabled ? (
          /* Active 2FA */
          <View className="gap-3 px-3 pt-3">
            <View className="rounded-lg border border-border bg-white p-4">
              <View className="flex-row items-center justify-between gap-2">
                <Text role="heading" aria-level={2} className="text-[15px] font-semibold">
                  Verifikasi dua langkah
                </Text>
                <Text className="text-[13px] font-medium text-om-success">Aktif</Text>
              </View>
              <Text className="mt-1 text-[13px] leading-5 text-muted-foreground">
                Masuk di perangkat baru memerlukan kode 6 digit dari aplikasi autentikator
              </Text>
              <Text
                style={{ fontVariant: ['tabular-nums'] }}
                className="mt-2.5 text-[12px] text-muted-foreground">
                {[
                  status?.confirmed_at ? `Aktif sejak ${formatDate(status.confirmed_at)}` : null,
                  `${status?.recovery_codes_remaining ?? 0} kode pemulihan tersisa`,
                ]
                  .filter(Boolean)
                  .join(' · ')}
              </Text>
            </View>

            {/* Recovery codes */}
            <View className="rounded-lg border border-border bg-white p-4">
              <Text role="heading" aria-level={2} className="text-[15px] font-semibold">
                Kode pemulihan
              </Text>
              <Text className="mt-1 text-[13px] leading-5 text-muted-foreground">
                Tiap kode dipakai satu kali jika kamu kehilangan akses ke autentikator
              </Text>

              {recoveryCodes ? (
                <View className="mt-4">
                  <View className="flex-row flex-wrap justify-between gap-y-2">
                    {recoveryCodes.map((code) => (
                      <View
                        key={code}
                        className="w-[48.5%] items-center rounded-sm border border-border bg-om-surface py-2">
                        <Text
                          selectable
                          style={{ fontVariant: ['tabular-nums'] }}
                          className="font-mono text-[13px] font-medium text-foreground">
                          {code}
                        </Text>
                      </View>
                    ))}
                  </View>

                  <View className="mt-4 flex-row gap-2">
                    <Button
                      variant="secondary"
                      size="sm"
                      onPress={() => {
                        void Clipboard.setStringAsync(recoveryCodes.join('\n'));
                        setCopiedAll(true);
                        announce('Semua kode tersalin');
                        setTimeout(() => setCopiedAll(false), 1800);
                      }}
                      className="min-h-10 flex-1 rounded-md bg-om-navy-soft">
                      <Icon
                        as={copiedAll ? Check : Copy}
                        size={15}
                        strokeWidth={1.6}
                        className="text-om-navy"
                      />
                      <Text className="text-[13px] font-medium text-om-navy">
                        {copiedAll ? 'Tersalin' : 'Salin semua'}
                      </Text>
                    </Button>
                    <Button
                      variant="outline"
                      size="sm"
                      disabled={busy}
                      onPress={() => openPasswordAction('regen-codes')}
                      className="min-h-10 flex-1 rounded-md border-border">
                      <Icon
                        as={RefreshCw}
                        size={14}
                        strokeWidth={1.6}
                        className="text-foreground"
                      />
                      <Text className="text-[13px] font-medium text-foreground">
                        Buat kode baru
                      </Text>
                    </Button>
                  </View>
                </View>
              ) : (
                <View className="mt-3 flex-row gap-2">
                  <Button
                    variant="outline"
                    disabled={busy}
                    onPress={() => openPasswordAction('view-codes')}
                    className="min-h-10 flex-1 rounded-md border-border">
                    <Text className="text-[13px] font-medium text-om-navy">Lihat kode</Text>
                  </Button>
                  <Button
                    variant="outline"
                    disabled={busy}
                    onPress={() => openPasswordAction('regen-codes')}
                    className="min-h-10 flex-1 rounded-md border-border">
                    <Text className="text-[13px] font-medium text-foreground">Buat baru</Text>
                  </Button>
                </View>
              )}

              {activeAction === 'view-codes' || activeAction === 'regen-codes' ? (
                <PasswordConfirmInline
                  title={
                    activeAction === 'regen-codes'
                      ? 'Konfirmasi kata sandi untuk membuat kode baru'
                      : 'Konfirmasi kata sandi untuk melihat kode'
                  }
                  submitLabel={activeAction === 'regen-codes' ? 'Buat kode baru' : 'Tampilkan'}
                  password={actionPassword}
                  error={actionPasswordError}
                  busy={busy}
                  onChange={(value) => {
                    setActionPassword(value);
                    setActionPasswordError(null);
                  }}
                  onSubmit={() => void handlePasswordAction()}
                  onCancel={() => openPasswordAction(null)}
                />
              ) : null}
            </View>

            {/* Disable 2FA */}
            <View className="rounded-lg border border-border bg-white p-4">
              <Text role="heading" aria-level={2} className="text-[15px] font-semibold">
                Nonaktifkan 2FA
              </Text>
              <Text className="mt-1 text-[13px] leading-5 text-muted-foreground">
                Akun hanya dilindungi kata sandi setelah dinonaktifkan
              </Text>

              {activeAction === 'disable' ? (
                <PasswordConfirmInline
                  title="Masukkan kata sandi untuk menonaktifkan"
                  submitLabel="Nonaktifkan"
                  destructive
                  password={actionPassword}
                  error={actionPasswordError}
                  busy={busy}
                  onChange={(value) => {
                    setActionPassword(value);
                    setActionPasswordError(null);
                  }}
                  onSubmit={() => void handlePasswordAction()}
                  onCancel={() => openPasswordAction(null)}
                />
              ) : (
                <Button
                  variant="outline"
                  disabled={busy}
                  onPress={() => openPasswordAction('disable')}
                  className="mt-3 min-h-10 self-start rounded-md border-destructive/40 px-4">
                  <Text className="text-[13px] font-medium text-destructive">Nonaktifkan 2FA</Text>
                </Button>
              )}
            </View>
          </View>
        ) : (
          /* Disabled 2FA */
          <View className="gap-3 px-3 pt-3">
            <View className="rounded-lg border border-border bg-white p-4">
              <View className="flex-row items-center justify-between gap-2">
                <Text role="heading" aria-level={2} className="text-[15px] font-semibold">
                  Verifikasi dua langkah
                </Text>
                <Text className="text-[13px] font-medium text-muted-foreground">
                  {pending ? 'Tertunda' : 'Nonaktif'}
                </Text>
              </View>
              <Text className="mt-1.5 text-[13px] leading-5 text-muted-foreground">
                Minta kode 6 digit dari aplikasi autentikator setiap kali masuk di perangkat baru.
                Setelah aktif, kamu juga mendapat 8 kode pemulihan.
              </Text>

              {pending ? (
                <Text className="mt-2 text-[12px] leading-4 text-om-warning">
                  Pengaturan sebelumnya belum selesai. Konfirmasi kata sandi untuk membuat kode QR
                  baru
                </Text>
              ) : null}

              <View className="my-4 h-px bg-border" />

              <PasswordField
                label="Kata sandi saat ini"
                value={enablePassword}
                onChangeText={(value) => {
                  setEnablePassword(value);
                  setEnablePasswordError(null);
                  setError(null);
                }}
                error={enablePasswordError}
                autoComplete="current-password"
                placeholder="Masukkan kata sandi"
                returnKeyType="done"
                onSubmitEditing={() => void handleStartSetup()}
              />
              <Button
                disabled={enablePassword.length === 0}
                loading={busy && !activeAction}
                onPress={() => void handleStartSetup()}
                className="mt-4 min-h-11 rounded-md">
                <Text className="text-[14px] font-medium">
                  {pending ? 'Buat kode QR baru' : 'Aktifkan 2FA'}
                </Text>
              </Button>

              {pending ? (
                activeAction === 'cancel-pending' ? (
                  <PasswordConfirmInline
                    title="Masukkan kata sandi untuk membatalkan"
                    submitLabel="Batalkan setup"
                    destructive
                    password={actionPassword}
                    error={actionPasswordError}
                    busy={busy}
                    onChange={(value) => {
                      setActionPassword(value);
                      setActionPasswordError(null);
                    }}
                    onSubmit={() => void handlePasswordAction()}
                    onCancel={() => openPasswordAction(null)}
                  />
                ) : (
                  <Button
                    variant="ghost"
                    disabled={busy}
                    onPress={() => openPasswordAction('cancel-pending')}
                    className="mt-1 min-h-10 rounded-md">
                    <Text className="text-[13px] font-medium text-muted-foreground">
                      Batalkan pengaturan tertunda
                    </Text>
                  </Button>
                )
              ) : null}
            </View>
          </View>
        )}
      </FormScroll>
    </Screen>
  );
}

function PasswordConfirmInline({
  title,
  submitLabel,
  destructive = false,
  password,
  error,
  busy,
  onChange,
  onSubmit,
  onCancel,
}: {
  title: string;
  submitLabel: string;
  destructive?: boolean;
  password: string;
  error: string | null;
  busy: boolean;
  onChange: (value: string) => void;
  onSubmit: () => void;
  onCancel: () => void;
}) {
  return (
    <View className="mt-4 border-t border-border pt-4">
      <PasswordField
        label={title}
        value={password}
        onChangeText={onChange}
        error={error}
        autoFocus
        autoComplete="current-password"
        placeholder="Kata sandi"
        returnKeyType="done"
        onSubmitEditing={onSubmit}
      />
      <View className="mt-3 flex-row gap-2">
        <Button
          variant="outline"
          disabled={busy}
          onPress={onCancel}
          className="min-h-10 flex-1 rounded-md border-border">
          <Text className="text-[13px] font-medium text-foreground">Batal</Text>
        </Button>
        <Button
          variant={destructive ? 'destructive' : 'default'}
          disabled={password.length === 0}
          loading={busy}
          onPress={onSubmit}
          className="min-h-10 flex-1 rounded-md">
          <Text className="text-[13px] font-medium">{submitLabel}</Text>
        </Button>
      </View>
    </View>
  );
}
