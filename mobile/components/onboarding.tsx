import { BrandLogo } from '@/components/brand-logo';
import { SafeAreaView } from '@/components/safe-area-view';
import { Button } from '@/components/ui/button';
import { Icon } from '@/components/ui/icon';
import { Text } from '@/components/ui/text';
import { useReducedMotion } from '@/lib/a11y';
import { Image } from 'expo-image';
import { StatusBar } from 'expo-status-bar';
import { ArrowRight } from 'lucide-react-native';
import { useEffect, useRef, useState } from 'react';
import {
  BackHandler,
  Pressable,
  ScrollView,
  View,
  useWindowDimensions,
  type NativeScrollEvent,
  type NativeSyntheticEvent,
} from 'react-native';

const SLIDES = [
  {
    title: 'Temukan favoritmu',
    body: 'Cari produk incaranmu atau lihat promo hari ini di Beranda.',
    image: require('@/assets/illustrations/png/intro-discover.png'),
  },
  {
    title: 'Cek total belanja',
    body: 'Bandingkan ongkir, lalu pilih cara bayar yang sesuai untukmu.',
    image: require('@/assets/illustrations/png/intro-checkout.png'),
  },
  {
    title: 'Pantau pesananmu',
    body: 'Cek status pembayaran dan lacak paketmu dari menu Akun.',
    image: require('@/assets/illustrations/png/intro-delivery.png'),
  },
] as const;

// AuthGate mounts the navigator only after onFinish, including when the user chooses to log in.
export function Onboarding({ onFinish }: { onFinish: (next?: 'login') => void }) {
  const { width, height, fontScale } = useWindowDimensions();
  const reduceMotion = useReducedMotion();
  const scrollRef = useRef<ScrollView>(null);
  const [index, setIndex] = useState(0);
  const indexRef = useRef(0);
  const finishedRef = useRef(false);

  const last = index === SLIDES.length - 1;
  const action = last ? 'Mulai belanja' : 'Lanjut';
  const compact = height < 680;
  const imageWidth = Math.min(
    360,
    width - 48,
    Math.round(height * (compact ? 0.34 / Math.min(fontScale, 1.4) : 0.42))
  );

  function finish(next?: 'login') {
    if (finishedRef.current) {
      return;
    }
    finishedRef.current = true;
    onFinish(next);
  }

  function syncIndex(event: NativeSyntheticEvent<NativeScrollEvent>) {
    const page = Math.min(
      SLIDES.length - 1,
      Math.max(0, Math.round(event.nativeEvent.contentOffset.x / width))
    );
    if (page !== indexRef.current) {
      indexRef.current = page;
      setIndex(page);
    }
  }

  useEffect(() => {
    scrollRef.current?.scrollTo({ x: width * indexRef.current, animated: false });
  }, [width]);

  useEffect(() => {
    const subscription = BackHandler.addEventListener('hardwareBackPress', () => {
      if (indexRef.current === 0) {
        return false;
      }
      scrollRef.current?.scrollTo({
        x: width * (indexRef.current - 1),
        animated: !reduceMotion,
      });
      return true;
    });

    return () => subscription.remove();
  }, [reduceMotion, width]);

  return (
    <SafeAreaView className="flex-1 bg-background">
      <StatusBar style="dark" />

      <View className="h-14 flex-row items-center justify-between px-6">
        <BrandLogo variant="dark" size={28} />
        {!last && (
          <Pressable
            accessibilityRole="button"
            accessibilityLabel="Lewati pengenalan"
            onPress={() => finish()}
            hitSlop={8}
            className="min-h-12 justify-center active:opacity-60">
            <Text className="text-[15px] font-medium text-muted-foreground">Lewati</Text>
          </Pressable>
        )}
      </View>

      {/* The tallest slide sets the pager height. On short screens only this group scrolls. */}
      <ScrollView
        style={{ flex: 1 }}
        contentContainerStyle={{ flexGrow: 1 }}
        showsVerticalScrollIndicator={false}
        bounces={false}>
        <ScrollView
          ref={scrollRef}
          horizontal
          pagingEnabled
          scrollsToTop={false}
          bounces={false}
          snapToInterval={width}
          decelerationRate="fast"
          disableIntervalMomentum
          showsHorizontalScrollIndicator={false}
          scrollEventThrottle={16}
          onScroll={syncIndex}
          onMomentumScrollEnd={syncIndex}
          style={{ flexGrow: 1, flexShrink: 0 }}
          contentContainerStyle={{ alignItems: 'center', paddingVertical: compact ? 8 : 16 }}>
          {SLIDES.map((slide, i) => (
            <View
              key={slide.title}
              style={{ width }}
              accessibilityElementsHidden={i !== index}
              importantForAccessibility={i === index ? 'auto' : 'no-hide-descendants'}
              className="items-center px-6">
              <Image
                source={slide.image}
                style={{ width: imageWidth, aspectRatio: 5 / 4 }}
                contentFit="contain"
                accessible={false}
              />
              <Text
                role="heading"
                aria-level={1}
                textBreakStrategy="balanced"
                className="text-center text-[27px] font-bold leading-[34px] text-om-navy"
                style={{ marginTop: compact ? 12 : 24 }}>
                {slide.title}
              </Text>
              <Text
                textBreakStrategy="balanced"
                className="max-w-[310px] text-center text-[16px] leading-6 text-muted-foreground"
                style={{ marginTop: compact ? 8 : 12 }}>
                {slide.body}
              </Text>
            </View>
          ))}
        </ScrollView>
      </ScrollView>
      <View className="w-full max-w-[480px] self-center px-6 pb-3 pt-2">
        <View
          accessibilityElementsHidden
          importantForAccessibility="no-hide-descendants"
          className="mb-6 flex-row items-center justify-center gap-2">
          {SLIDES.map((slide, i) => (
            <View
              key={slide.title}
              className={`h-2 rounded-full ${i === index ? 'w-6 bg-om-navy' : 'w-2 bg-om-navy/20'}`}
            />
          ))}
        </View>
        <Button
          accessibilityLabel={action}
          accessibilityHint={`Halaman ${index + 1} dari ${SLIDES.length}`}
          className="min-h-[52px] rounded-lg"
          onPress={() =>
            last
              ? finish()
              : scrollRef.current?.scrollTo({ x: width * (index + 1), animated: !reduceMotion })
          }>
          <Text className="shrink text-center text-[16px] font-semibold">{action}</Text>
          {!last && <Icon as={ArrowRight} size={20} accessible={false} />}
        </Button>

        <Pressable
          accessibilityRole="button"
          accessibilityLabel="Sudah punya akun? Masuk"
          onPress={() => finish('login')}
          className="mt-1 min-h-12 items-center justify-center active:opacity-60">
          <Text className="text-center text-[14px] text-muted-foreground">
            Sudah punya akun? <Text className="text-[14px] font-semibold text-om-navy">Masuk</Text>
          </Text>
        </Pressable>
      </View>
    </SafeAreaView>
  );
}
