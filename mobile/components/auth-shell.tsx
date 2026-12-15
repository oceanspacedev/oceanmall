import { BrandLogo } from '@/components/brand-logo';
import { Icon } from '@/components/ui/icon';
import { Text } from '@/components/ui/text';
import { COLORS } from '@/lib/theme';
import { useRouter } from 'expo-router';
import { ChevronLeft } from 'lucide-react-native';
import type { ReactNode, RefObject } from 'react';
import { Platform, Pressable, ScrollView, View } from 'react-native';
import { SafeAreaView, useBottomPad } from '@/components/safe-area-view';
import { KeyboardAvoider } from '@/components/keyboard-avoider';

/** Navy brand header with the form on a white sheet (login, register, reset). */
export function AuthShell({
  title,
  subtitle,
  scrollRef,
  children,
}: {
  title: string;
  /** One line under the title (white, 80%). */
  subtitle?: string;
  /** Lets a form scroll to the top (`scrollTo({ y: 0 })`) when it shows an error banner. */
  scrollRef?: RefObject<ScrollView | null>;
  children: ReactNode;
}) {
  const router = useRouter();
  // The last link must clear the Android navigation bar at the end of the scroll.
  const bottomPad = useBottomPad(24);

  const content = (
    <ScrollView
      ref={scrollRef}
      className="flex-1"
      contentContainerClassName="grow"
      keyboardShouldPersistTaps="handled"
      // iOS insets the scroll content itself; Android is handled by the KeyboardAvoider
      // below. Using both on iOS would adjust twice and leave a blank gap.
      automaticallyAdjustKeyboardInsets
      bounces={false}>
      <View className="px-5 pb-7 pt-2">
        <Pressable
          accessibilityRole="button"
          accessibilityLabel="Kembali"
          onPress={() => (router.canGoBack() ? router.back() : router.replace('/(tabs)'))}
          hitSlop={8}
          className="-ml-2 h-10 w-10 items-center justify-center rounded-full active:bg-white/10">
          <Icon as={ChevronLeft} size={24} color={COLORS.white} />
        </Pressable>
        <View className="mt-2">
          <BrandLogo variant="light" size={36} />
        </View>
        <Text role="heading" aria-level={1} className="mt-4 text-[24px] font-bold leading-8 text-white">
          {title}
        </Text>
        {subtitle ? <Text className="mt-1 text-[14px] leading-5 text-white/80">{subtitle}</Text> : null}
      </View>
      <View className="flex-1 rounded-t-[28px] bg-white px-5 pt-7" style={{ paddingBottom: bottomPad }}>
        {children}
      </View>
    </ScrollView>
  );

  return (
    <SafeAreaView className="flex-1 bg-om-navy" edges={['top']}>
      {Platform.OS === 'android' ? <KeyboardAvoider>{content}</KeyboardAvoider> : content}
    </SafeAreaView>
  );
}
