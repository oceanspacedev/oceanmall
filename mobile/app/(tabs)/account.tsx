import { BrandRefreshControl } from '@/components/brand-refresh-control';
import { MenuRow } from '@/components/shop';
import { Avatar, AvatarFallback } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import { Icon } from '@/components/ui/icon';
import { Text } from '@/components/ui/text';
import { WelcomeBanner } from '@/components/welcome-banner';
import { api } from '@/lib/api';
import { useAuth } from '@/lib/auth';
import { confirmAlert } from '@/lib/confirm';
import { APP_VERSION } from '@/lib/legal-content';
import { useUnreadCount } from '@/lib/notifications';
import { ripple } from '@/lib/ripple';
import { contactSupport, supportChannels } from '@/lib/support';
import { useRefresh } from '@/lib/use-refresh';
import { cn } from '@/lib/utils';
import { consumeWelcomePending } from '@/lib/welcome';
import { Link, useFocusEffect, useRouter, useScrollToTop, type Href } from 'expo-router';
import {
  Bell,
  ChevronRight,
  CircleCheckBig,
  FileText,
  Info,
  LifeBuoy,
  LogOut,
  MapPin,
  MessageCircle,
  PackageOpen,
  ShieldCheck,
  Truck,
  UserRound,
  Wallet,
  type LucideIcon,
} from 'lucide-react-native';
import { useCallback, useRef, useState } from 'react';
import { Pressable, ScrollView, View } from 'react-native';
import { SafeAreaView } from '@/components/safe-area-view';

type OrderCounts = Partial<
  Record<'unpaid' | 'processing' | 'shipped' | 'completed' | 'cancelled', number>
>;

const ORDER_SHORTCUTS: { key: keyof OrderCounts; label: string; icon: LucideIcon }[] = [
  { key: 'unpaid', label: 'Belum bayar', icon: Wallet },
  { key: 'processing', label: 'Diproses', icon: PackageOpen },
  { key: 'shipped', label: 'Dikirim', icon: Truck },
  { key: 'completed', label: 'Selesai', icon: CircleCheckBig },
];

export default function AccountScreen() {
  const { user, sessionPending, retrySession, logout } = useAuth();
  const router = useRouter();
  const { unread, refresh: refreshUnread } = useUnreadCount();
  const [counts, setCounts] = useState<OrderCounts>({});
  const [welcome, setWelcome] = useState(false);
  const scrollRef = useRef<ScrollView>(null);
  useScrollToTop(scrollRef);

  const loadCounts = useCallback(async () => {
    if (!user) {
      setCounts({});
      return;
    }
    try {
      const res = await api<{ meta?: { counts?: OrderCounts } }>('/orders');
      setCounts(res.meta?.counts ?? {});
    } catch {
      // Keep the last counts: a failed refresh must not blank the badges.
    }
  }, [user]);

  useFocusEffect(
    useCallback(() => {
      void loadCounts();
    }, [loadCounts])
  );

  // The welcome nudge shows once, right after sign-up (register.tsx sets the flag), and is gone
  // as soon as the customer leaves the tab.
  useFocusEffect(
    useCallback(() => {
      if (consumeWelcomePending()) {
        setWelcome(true);
      }
      return () => setWelcome(false);
    }, [])
  );

  const { refreshing, onRefresh } = useRefresh(
    useCallback(async () => {
      // A signed-in session whose profile has not loaded yet asks for it again.
      await Promise.all([user ? loadCounts() : retrySession(), refreshUnread()]);
    }, [user, loadCounts, retrySession, refreshUnread])
  );

  const initials = user
    ? `${user.first_name?.[0] ?? ''}${user.last_name?.[0] ?? ''}`.toUpperCase() || 'OM'
    : '';
  const showWelcome = welcome && Boolean(user);
  const channels = supportChannels();

  // The legal and help pages are new routes: typed routes only know them after Metro regenerates.
  const open = (path: Href) => router.push(path);

  const confirmLogout = () =>
    confirmAlert('Keluar dari akun?', 'Kamu bisa masuk lagi kapan saja.', [
      { text: 'Batal', style: 'cancel' },
      { text: 'Keluar', style: 'destructive', onPress: () => void logout() },
    ]);

  return (
    <SafeAreaView className="flex-1 bg-om-navy" edges={['top']}>
      <ScrollView
        ref={scrollRef}
        className="flex-1 bg-om-surface"
        contentContainerClassName="pb-8"
        refreshControl={
          user || sessionPending ? (
            <BrandRefreshControl refreshing={refreshing} onRefresh={onRefresh} />
          ) : undefined
        }>
        {/* Profile header */}
        <View className="bg-om-navy px-4 pb-6 pt-4">
          {user ? (
            <Pressable
              accessibilityRole="button"
              accessibilityLabel={`${user.first_name} ${user.last_name}, ${user.email}. Buka profil`}
              onPress={() => router.push('/profile')}
              className="flex-row items-center gap-3 active:opacity-80">
              <Avatar
                alt={`${user.first_name} ${user.last_name}`}
                className="size-12 border border-white/30">
                <AvatarFallback className="bg-white/15">
                  <Text className="text-base font-medium text-white">{initials}</Text>
                </AvatarFallback>
              </Avatar>
              <View className="flex-1">
                <Text
                  role="heading"
                  aria-level={1}
                  className="text-base font-medium text-white"
                  numberOfLines={1}>
                  {user.first_name} {user.last_name}
                </Text>
                <Text className="text-xs text-white/75" numberOfLines={1}>
                  {user.email}
                </Text>
              </View>
              <Icon as={ChevronRight} size={20} color="rgba(255,255,255,0.8)" />
            </Pressable>
          ) : sessionPending ? (
            // Signed in, but the profile is still on its way (slow or failing /auth/me): never
            // offer Masuk/Daftar here, since signing in again ends the session on other devices.
            <View accessibilityLiveRegion="polite">
              <Text role="heading" aria-level={1} className="text-base font-medium text-white">
                Memuat akunmu…
              </Text>
              <Text className="mt-1 text-sm text-white/80">
                Koneksi lambat. Tarik ke bawah untuk mencoba lagi.
              </Text>
              <Button
                className="mt-4 bg-white"
                loading={refreshing}
                onPress={() => void onRefresh()}>
                <Text className="text-om-navy">Coba lagi</Text>
              </Button>
            </View>
          ) : (
            <View>
              <Text role="heading" aria-level={1} className="text-base font-medium text-white">
                Masuk untuk melacak pesanan dan menyimpan alamat
              </Text>
              <View className="mt-4 flex-row gap-3">
                <Button className="flex-1 bg-white" onPress={() => router.push('/login')}>
                  <Text className="text-om-navy">Masuk</Text>
                </Button>
                <Link href="/register" asChild>
                  <Button variant="outline" className="flex-1 border-white/60 bg-transparent">
                    <Text className="text-white">Daftar</Text>
                  </Button>
                </Link>
              </View>
            </View>
          )}
        </View>

        {showWelcome && user ? (
          <WelcomeBanner
            firstName={user.first_name}
            onShop={() => {
              setWelcome(false);
              router.navigate('/(tabs)');
            }}
            onDismiss={() => setWelcome(false)}
          />
        ) : null}

        <View className="mx-3 mt-3 rounded-lg border border-border bg-white px-2 py-3">
          <View className="flex-row">
            {ORDER_SHORTCUTS.map((item) => {
              const count = user ? (counts[item.key] ?? 0) : 0;
              return (
                <Pressable
                  key={item.key}
                  accessibilityRole="button"
                  accessibilityLabel={count > 0 ? `${item.label}, ${count} pesanan` : item.label}
                  onPress={() =>
                    user
                      ? router.push({ pathname: '/orders', params: { status: item.key } })
                      : sessionPending
                        ? // Still signed in: load the profile instead of offering a new sign-in.
                          void onRefresh()
                        : // The tapped status survives sign-in: login sends them back to that tab.
                          router.push({
                            pathname: '/login',
                            params: { redirect: `/orders?status=${item.key}` },
                          })
                  }
                  android_ripple={ripple.row}
                  className="flex-1 items-center gap-2 rounded-md py-1 active:opacity-70">
                  <View>
                    <Icon
                      as={item.icon}
                      size={20}
                      className={user ? 'text-om-navy' : 'text-muted-foreground'}
                    />
                    {count > 0 ? (
                      <View className="absolute -right-3 -top-2 min-w-5 items-center rounded-full border border-white bg-om-navy px-1">
                        <Text
                          className="text-2xs font-medium text-white"
                          maxFontSizeMultiplier={1.2}
                          style={{ fontVariant: ['tabular-nums'] }}>
                          {count > 99 ? '99+' : count}
                        </Text>
                      </View>
                    ) : null}
                  </View>
                  <Text
                    className={cn(
                      'text-center text-xs',
                      user ? 'text-foreground' : 'text-muted-foreground'
                    )}>
                    {item.label}
                  </Text>
                </Pressable>
              );
            })}
          </View>
        </View>

        {user ? (
          <View className="mx-3 mt-3 overflow-hidden rounded-lg border border-border bg-white">
            <MenuRow
              icon={MapPin}
              label="Daftar alamat"
              onPress={() => router.push('/addresses')}
            />
            <MenuRow
              icon={Bell}
              label="Notifikasi"
              badge={unread}
              onPress={() => router.push('/notifications')}
            />
            <MenuRow
              icon={UserRound}
              label="Profil & keamanan"
              onPress={() => router.push('/profile')}
            />
            <MenuRow icon={LogOut} label="Keluar" danger last onPress={confirmLogout} />
          </View>
        ) : null}

        {/* Help, legal and about: for guests and signed-in customers alike. */}
        <View className="mx-3 mt-3 overflow-hidden rounded-lg border border-border bg-white">
          <MenuRow icon={LifeBuoy} label="Pusat bantuan" onPress={() => open('/about')} />
          {channels.length > 0 ? (
            <MenuRow
              icon={MessageCircle}
              label="Hubungi kami"
              hint={channels.length > 1 ? 'WhatsApp atau email' : channels[0].label}
              onPress={contactSupport}
            />
          ) : null}
          <MenuRow
            icon={FileText}
            label="Syarat & ketentuan"
            onPress={() => open('/legal/syarat-ketentuan')}
          />
          <MenuRow
            icon={ShieldCheck}
            label="Kebijakan privasi"
            onPress={() => open('/legal/kebijakan-privasi')}
          />
          <MenuRow
            icon={Info}
            label="Tentang OceanMall"
            hint={`Versi ${APP_VERSION}`}
            onPress={() => open('/about')}
            last
          />
        </View>
      </ScrollView>
    </SafeAreaView>
  );
}
