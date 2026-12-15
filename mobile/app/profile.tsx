import { DeleteAccountSheet } from '@/components/delete-account-sheet';
import { LoginPrompt } from '@/components/login-prompt';
import { useBottomPad } from '@/components/safe-area-view';
import { Screen } from '@/components/screen';
import { Avatar, AvatarFallback } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import { Icon } from '@/components/ui/icon';
import { Text } from '@/components/ui/text';
import { errorMessage, resendVerificationEmail } from '@/lib/api';
import { useAuth } from '@/lib/auth';
import { ripple } from '@/lib/ripple';
import { toast } from '@/lib/toast';
import { cn } from '@/lib/utils';
import { useFocusEffect, useRouter, type Href } from 'expo-router';
import {
  ChevronRight,
  KeyRound,
  Mail,
  MailWarning,
  Phone,
  ShieldCheck,
  Trash2,
  UserRound,
  type LucideIcon,
} from 'lucide-react-native';
import { useCallback, useState } from 'react';
import { Platform, Pressable, ScrollView, View } from 'react-native';

/** Pressed feedback for a row: ripple on Android, subtle gray wash on iOS (never both). */
const ROW_PRESSED = Platform.OS === 'ios' ? 'active:bg-om-surface' : '';

export default function ProfileScreen() {
  const bottomPad = useBottomPad(32);
  const { user, refresh } = useAuth();
  const router = useRouter();
  const [deleteOpen, setDeleteOpen] = useState(false);
  const [resending, setResending] = useState(false);

  // Keeps 2FA and email verification status current after returning from sub-screens.
  const signedIn = Boolean(user);
  useFocusEffect(
    useCallback(() => {
      if (signedIn) {
        void refresh().catch(() => undefined);
      }
    }, [signedIn, refresh])
  );

  async function resendVerify() {
    if (resending) {
      return;
    }
    setResending(true);
    try {
      const res = await resendVerificationEmail();
      toast.show({ tone: 'success', message: res.message || 'Email verifikasi dikirim ulang' });
    } catch (e) {
      toast.show({
        tone: 'error',
        message: errorMessage(e, 'Gagal mengirim ulang email verifikasi'),
      });
    } finally {
      setResending(false);
    }
  }

  if (!user) {
    return (
      <Screen title="Profil & keamanan">
        <LoginPrompt
          icon={UserRound}
          title="Masuk ke akunmu"
          body="Kelola data diri dan keamanan akun setelah masuk."
          redirect="/profile"
        />
      </Screen>
    );
  }

  const fullName = `${user.first_name ?? ''} ${user.last_name ?? ''}`.trim();
  const initials =
    `${user.first_name?.[0] ?? ''}${user.last_name?.[0] ?? ''}`.toUpperCase() || 'OM';
  const emailVerified = Boolean(user.email_verified_at);
  const twoFactorEnabled = Boolean(user.two_factor_enabled);
  const twoFactorPending = Boolean(user.two_factor_pending) && !twoFactorEnabled;

  const edit = (field: 'name' | 'email' | 'phone') =>
    router.push({ pathname: '/profile-edit', params: { field } });

  return (
    <Screen title="Profil & keamanan" surface>
      <ScrollView
        className="flex-1"
        contentContainerStyle={{ paddingTop: 12, paddingBottom: bottomPad }}>
        {/* Account identity */}
        <View
          accessible
          accessibilityLabel={`${fullName}, ${user.email}`}
          className="mx-3 flex-row items-center gap-3 rounded-lg border border-border bg-white p-4">
          <Avatar alt={fullName} className="size-12">
            <AvatarFallback className="bg-om-navy">
              <Text className="text-[16px] font-semibold text-white">{initials}</Text>
            </AvatarFallback>
          </Avatar>
          <View className="min-w-0 flex-1">
            <Text className="text-[16px] font-semibold text-foreground" numberOfLines={1}>
              {fullName}
            </Text>
            <Text className="mt-0.5 text-[13px] text-muted-foreground" numberOfLines={1}>
              {user.email}
            </Text>
          </View>
        </View>

        {/* Unverified email notice */}
        {!emailVerified ? (
          <View className="mx-3 mt-3 rounded-lg border border-border bg-white p-4">
            <View className="flex-row items-start gap-3">
              <View className="mt-0.5 w-5 items-center">
                <Icon as={MailWarning} size={18} strokeWidth={1.6} className="text-om-warning" />
              </View>
              <View className="flex-1">
                <Text className="text-[14px] font-medium text-foreground">
                  Email belum terverifikasi
                </Text>
                <Text className="mt-1 text-[13px] leading-5 text-muted-foreground">
                  Verifikasi emailmu agar notifikasi pesanan dan pembayaran selalu masuk ke alamat
                  yang valid. Kamu tetap bisa belanja tanpa menunggu verifikasi.
                </Text>
                <Button
                  size="sm"
                  variant="outline"
                  loading={resending}
                  onPress={() => void resendVerify()}
                  className="mt-3 self-start rounded-md border-border">
                  <Text className="text-[13px] font-medium text-om-navy">
                    Kirim ulang verifikasi
                  </Text>
                </Button>
              </View>
            </View>
          </View>
        ) : null}

        {/* Personal info */}
        <SectionLabel>Informasi pribadi</SectionLabel>
        <View className="mx-3 overflow-hidden rounded-lg border border-border bg-white">
          <ProfileRow icon={UserRound} label="Nama" value={fullName} onPress={() => edit('name')} />
          <ProfileRow
            icon={Mail}
            label="Email"
            value={user.email}
            status={emailVerified ? 'Terverifikasi' : 'Belum verifikasi'}
            statusTone={emailVerified ? 'success' : 'warning'}
            onPress={() => edit('email')}
          />
          <ProfileRow
            icon={Phone}
            label="Nomor HP"
            value={user.phone_number || 'Belum diisi'}
            muted={!user.phone_number}
            onPress={() => edit('phone')}
            last
          />
        </View>

        {/* Security */}
        <SectionLabel>Keamanan</SectionLabel>
        <View className="mx-3 overflow-hidden rounded-lg border border-border bg-white">
          <ActionRow
            icon={KeyRound}
            title="Kata sandi"
            subtitle="Perangkat lain otomatis keluar saat diubah"
            onPress={() => router.push('/change-password')}
          />
          <ActionRow
            icon={ShieldCheck}
            title="Verifikasi dua langkah"
            subtitle="Kode 6 digit dari aplikasi autentikator"
            status={twoFactorEnabled ? 'Aktif' : twoFactorPending ? 'Tertunda' : 'Nonaktif'}
            statusTone={twoFactorEnabled ? 'success' : twoFactorPending ? 'warning' : 'muted'}
            onPress={() => router.push('/two-factor' as Href)}
            last
          />
        </View>
        <Text className="mx-3 mt-2 text-[12px] leading-4 text-muted-foreground">
          Satu akun aktif di satu perangkat. Masuk di perangkat lain otomatis mengeluarkan sesi lama
        </Text>

        {/* Account */}
        <SectionLabel>Akun</SectionLabel>
        <View className="mx-3 overflow-hidden rounded-lg border border-border bg-white">
          <ActionRow
            icon={Trash2}
            danger
            title="Hapus akun"
            subtitle="Data pribadi dihapus permanen"
            onPress={() => setDeleteOpen(true)}
            last
          />
        </View>
      </ScrollView>

      <DeleteAccountSheet visible={deleteOpen} onClose={() => setDeleteOpen(false)} />
    </Screen>
  );
}

function SectionLabel({ children }: { children: string }) {
  return (
    <Text
      role="heading"
      aria-level={2}
      className="mx-3 mb-2 mt-5 text-[13px] font-medium text-muted-foreground">
      {children}
    </Text>
  );
}

type StatusTone = 'success' | 'warning' | 'muted';

function statusColor(tone: StatusTone): string {
  if (tone === 'success') {
    return 'text-om-success';
  }
  if (tone === 'warning') {
    return 'text-om-warning';
  }
  return 'text-muted-foreground';
}

function ProfileRow({
  icon,
  label,
  value,
  status,
  statusTone = 'muted',
  muted = false,
  onPress,
  last = false,
}: {
  icon: LucideIcon;
  label: string;
  value: string;
  status?: string;
  statusTone?: StatusTone;
  muted?: boolean;
  onPress: () => void;
  last?: boolean;
}) {
  return (
    <Pressable
      accessibilityRole="button"
      accessibilityLabel={`Ubah ${label}, ${value}`}
      onPress={onPress}
      android_ripple={ripple.row}
      className={cn('min-h-14 flex-row items-center gap-3 px-4', ROW_PRESSED)}>
      <View className="w-5 items-center">
        <Icon as={icon} size={18} strokeWidth={1.75} className="text-om-navy" />
      </View>
      <View
        className={cn(
          'min-w-0 flex-1 flex-row items-center gap-2 py-3.5',
          !last && 'border-b border-border'
        )}>
        <View className="min-w-0 flex-1">
          <View className="flex-row items-center gap-2">
            <Text className="text-[12px] text-muted-foreground">{label}</Text>
            {status ? (
              <Text className={cn('text-[12px] font-medium', statusColor(statusTone))}>
                {status}
              </Text>
            ) : null}
          </View>
          <Text
            className={cn(
              'mt-0.5 text-[14px]',
              muted ? 'text-muted-foreground' : 'font-medium text-foreground'
            )}
            numberOfLines={1}>
            {value}
          </Text>
        </View>
        <Icon as={ChevronRight} size={16} strokeWidth={1.6} className="text-muted-foreground" />
      </View>
    </Pressable>
  );
}

function ActionRow({
  icon,
  title,
  subtitle,
  status,
  statusTone = 'muted',
  danger = false,
  onPress,
  last = false,
}: {
  icon: LucideIcon;
  title: string;
  subtitle: string;
  status?: string;
  statusTone?: StatusTone;
  danger?: boolean;
  onPress: () => void;
  last?: boolean;
}) {
  return (
    <Pressable
      accessibilityRole="button"
      accessibilityLabel={[title, status, subtitle].filter(Boolean).join(', ')}
      onPress={onPress}
      android_ripple={ripple.row}
      className={cn('min-h-14 flex-row items-center gap-3 px-4', ROW_PRESSED)}>
      <View className="w-5 items-center">
        <Icon
          as={icon}
          size={18}
          strokeWidth={1.75}
          className={danger ? 'text-destructive' : 'text-om-navy'}
        />
      </View>
      <View
        className={cn(
          'min-w-0 flex-1 flex-row items-center gap-2 py-3.5',
          !last && 'border-b border-border'
        )}>
        <View className="min-w-0 flex-1">
          <Text
            className={cn(
              'text-[14px] font-medium',
              danger ? 'text-destructive' : 'text-foreground'
            )}>
            {title}
          </Text>
          <Text className="mt-0.5 text-[12px] leading-4 text-muted-foreground">{subtitle}</Text>
        </View>
        {status ? (
          <Text className={cn('text-[12px] font-medium', statusColor(statusTone))}>{status}</Text>
        ) : null}
        <Icon as={ChevronRight} size={16} strokeWidth={1.6} className="text-muted-foreground" />
      </View>
    </Pressable>
  );
}
