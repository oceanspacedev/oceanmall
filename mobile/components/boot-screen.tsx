import { Text } from '@/components/ui/text';
import { COLORS } from '@/lib/theme';
import { Image } from 'expo-image';
import { ActivityIndicator, Platform, View } from 'react-native';

// Both platforms show the white lockup (mark + OCEANMALL). Android 12+ masks the native splash
// icon to a 192dp circle, so Android uses 144dp (matching app.json android.imageWidth) while iOS
// uses 200pt.
const LOGO_SIZE = Platform.OS === 'android' ? 144 : 200;
const SPINNER_OFFSET = Platform.OS === 'android' ? 88 : 116;

const LOCKUP = require('@/assets/images/splash-icon.png');

/**
 * Shown when the app is slow to get ready. Navy in both color schemes (like the native splash),
 * with the logo in the same place and size so the hand-off from the splash does not jump.
 */
export function BootScreen() {
  return (
    <View
      accessible
      accessibilityLabel="Menyiapkan OceanMall"
      accessibilityLiveRegion="polite"
      className="flex-1 items-center justify-center"
      // The exact native-splash navy (not the om-navy token, which computes one unit off).
      style={{ backgroundColor: COLORS.navy }}>
      <Image
        source={LOCKUP}
        style={{ width: LOGO_SIZE, height: LOGO_SIZE }}
        contentFit="contain"
        accessible={false}
      />
      {/* Absolute so the logo stays exactly where the native splash drew it. */}
      <View
        pointerEvents="none"
        className="absolute inset-x-0 items-center"
        style={{ top: '50%', marginTop: SPINNER_OFFSET }}>
        <ActivityIndicator color={COLORS.white} />
        <Text className="mt-3 text-[13px] text-white/70" maxFontSizeMultiplier={1.2}>
          Menyiapkan OceanMall…
        </Text>
      </View>
    </View>
  );
}
