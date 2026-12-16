import { useBottomPad } from '@/components/safe-area-view';
import { Button } from '@/components/ui/button';
import { Icon } from '@/components/ui/icon';
import { Text } from '@/components/ui/text';
import { announce } from '@/lib/a11y';
import { useNetwork } from '@/lib/network';
import { cn } from '@/lib/utils';
import { Image } from 'expo-image';
import type { LucideIcon } from 'lucide-react-native';
import { useEffect, type ReactNode } from 'react';
import { Platform, Pressable, ScrollView, View } from 'react-native';

const ILLUSTRATIONS = {
  'cart-empty': require('@/assets/illustrations/png/cart-empty.png'),
  'search-empty': require('@/assets/illustrations/png/search-empty.png'),
  'orders-empty': require('@/assets/illustrations/png/orders-empty.png'),
  'notifications-empty': require('@/assets/illustrations/png/notifications-empty.png'),
  'addresses-empty': require('@/assets/illustrations/png/addresses-empty.png'),
  'catalog-empty': require('@/assets/illustrations/png/catalog-empty.png'),
  offline: require('@/assets/illustrations/png/offline.png'),
  'load-error': require('@/assets/illustrations/png/load-error.png'),
};

/**
 * Screens and tabs own their scroll view. Use "content" inside a growing ScrollView or
 * FlatList, and "compact" for a short section within a larger page.
 */
export function EmptyState({
  icon,
  title,
  message,
  actionLabel,
  onAction,
  secondaryLabel,
  onSecondary,
  tone = 'default',
  layout = 'screen',
  illustration,
  className,
  children,
}: {
  icon?: LucideIcon;
  title: string;
  message: string;
  actionLabel?: string;
  onAction?: () => void;
  secondaryLabel?: string;
  onSecondary?: () => void;
  tone?: 'default' | 'error';
  layout?: 'screen' | 'tab' | 'content' | 'compact';
  illustration?: keyof typeof ILLUSTRATIONS;
  className?: string;
  children?: ReactNode;
}) {
  const { offline } = useNetwork();
  const bottomInset = useBottomPad(0);
  const compact = layout === 'compact';
  const isError = tone === 'error';
  const spoken = `${title}. ${message}`;
  const Glyph = icon;
  const errorImage = offline ? 'offline' : 'load-error';
  const image = illustration ?? (isError && !Glyph ? errorImage : undefined);

  useEffect(() => {
    // Android reads the live region below; iOS needs an explicit announcement.
    if (isError && Platform.OS === 'ios') {
      announce(spoken);
    }
  }, [isError, spoken]);

  const content = (
    <View
      accessibilityLiveRegion={isError ? 'polite' : undefined}
      className={cn(
        'items-center justify-center px-6',
        compact ? 'py-8' : 'grow bg-background pb-14 pt-6',
        className
      )}>
      {image || Glyph ? (
        <View
          className={cn(
            'items-center justify-center',
            compact ? 'mb-3 h-[84px] w-28' : 'mb-4 h-[120px] w-40'
          )}>
          {image ? (
            <Image
              source={ILLUSTRATIONS[image]}
              style={{ width: '100%', height: '100%' }}
              contentFit="contain"
              accessible={false}
            />
          ) : Glyph ? (
            <View
              className={cn(
                'items-center justify-center rounded-full',
                compact ? 'size-[72px]' : 'size-24',
                isError ? 'bg-om-sale-soft' : 'bg-om-navy-soft'
              )}>
              <Icon
                as={Glyph}
                size={compact ? 30 : 40}
                className={isError ? 'text-om-sale' : 'text-om-navy'}
              />
            </View>
          ) : null}
        </View>
      ) : null}

      <Text
        role="heading"
        aria-level={2}
        textBreakStrategy="balanced"
        className={cn(
          'text-center font-semibold text-foreground',
          compact ? 'text-[16px] leading-[22px]' : 'text-[20px] leading-[26px]'
        )}>
        {title}
      </Text>
      <Text
        textBreakStrategy="balanced"
        className="mt-2 max-w-[280px] text-center text-[14px] leading-[21px] text-muted-foreground">
        {message}
      </Text>

      {actionLabel && onAction ? (
        <Button className="mt-6 min-h-11 w-[216px] max-w-full rounded-md" onPress={onAction}>
          <Text className="shrink text-center text-[14px] font-medium">{actionLabel}</Text>
        </Button>
      ) : null}
      {secondaryLabel && onSecondary ? (
        <Pressable
          accessibilityRole="button"
          onPress={onSecondary}
          className="mt-2 min-h-11 items-center justify-center px-4 active:opacity-60">
          <Text className="text-center text-[14px] font-bold text-om-navy">{secondaryLabel}</Text>
        </Pressable>
      ) : null}
      {children}
    </View>
  );

  if (layout === 'content' || compact) {
    return content;
  }

  return (
    <ScrollView
      className="flex-1"
      contentContainerStyle={{ flexGrow: 1, paddingBottom: layout === 'screen' ? bottomInset : 0 }}
      keyboardShouldPersistTaps="handled"
      keyboardDismissMode="on-drag"
      automaticallyAdjustKeyboardInsets>
      {content}
    </ScrollView>
  );
}
