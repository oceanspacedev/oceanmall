import { BrandLogo } from '@/components/brand-logo';
import { KeyboardAvoider } from '@/components/keyboard-avoider';
import { SafeAreaView, useBottomPad } from '@/components/safe-area-view';
import { Icon } from '@/components/ui/icon';
import { Text } from '@/components/ui/text';
import { useNetwork } from '@/lib/network';
import { ripple } from '@/lib/ripple';
import { COLORS } from '@/lib/theme';
import { useFocusEffect, useRouter } from 'expo-router';
import { StatusBar } from 'expo-status-bar';
import { ChevronLeft } from 'lucide-react-native';
import { useCallback, useState, type ReactNode, type RefObject } from 'react';
import { Platform, Pressable, ScrollView, View } from 'react-native';

/**
 * Auth screens (login, register, forgot and reset password): a white top bar with Back and the
 * OceanMall logo, then the title and the form. Same grammar as the intro and the web auth pages.
 */
export function AuthShell({
  title,
  subtitle,
  scrollRef,
  children,
}: {
  title: string;
  /** One line under the title. */
  subtitle?: string;
  /** Lets a form scroll to the top (`scrollTo({ y: 0 })`) when it shows an error banner. */
  scrollRef?: RefObject<ScrollView | null>;
  children: ReactNode;
}) {
  const router = useRouter();
  const { offline } = useNetwork();
  const [focused, setFocused] = useState(true);
  // The last link must clear the Android navigation bar at the end of the scroll.
  const bottomPad = useBottomPad(24);

  // The app's status bar is light (every header is navy). This screen has a white top, so it asks
  // for dark icons while it is focused; the offline strip is amber, which wants light icons.
  useFocusEffect(
    useCallback(() => {
      setFocused(true);
      return () => setFocused(false);
    }, [])
  );

  const content = (
    <ScrollView
      ref={scrollRef}
      className="flex-1"
      contentContainerClassName="grow"
      keyboardShouldPersistTaps="handled"
      keyboardDismissMode="on-drag"
      // iOS insets the scroll content itself; Android is handled by the KeyboardAvoider
      // below. Using both on iOS would adjust twice and leave a blank gap.
      automaticallyAdjustKeyboardInsets
      bounces={false}>
      <View className="flex-1 px-5 pt-6" style={{ paddingBottom: bottomPad }}>
        <View className="mb-6">
          <Text
            role="heading"
            aria-level={1}
            className="text-[22px] font-bold leading-7 text-om-navy">
            {title}
          </Text>
          {subtitle ? (
            <Text className="mt-1.5 text-[14px] leading-5 text-muted-foreground">{subtitle}</Text>
          ) : null}
        </View>
        {children}
      </View>
    </ScrollView>
  );

  return (
    <SafeAreaView className="flex-1 bg-background" edges={['top']}>
      {focused && !offline ? <StatusBar style="dark" /> : null}
      <View className="h-[52px] flex-row items-center justify-between border-b border-border bg-background px-1">
        <Pressable
          accessibilityRole="button"
          accessibilityLabel="Kembali"
          onPress={() => (router.canGoBack() ? router.back() : router.replace('/(tabs)'))}
          android_ripple={ripple.icon}
          className="h-11 w-11 items-center justify-center active:opacity-60">
          <Icon as={ChevronLeft} size={22} color={COLORS.navy} />
        </Pressable>
        <BrandLogo variant="dark" size={24} />
        <View className="h-11 w-11" />
      </View>
      {Platform.OS === 'android' ? <KeyboardAvoider>{content}</KeyboardAvoider> : content}
    </SafeAreaView>
  );
}
