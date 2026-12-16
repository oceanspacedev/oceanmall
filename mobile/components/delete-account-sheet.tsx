import { ErrorBanner } from '@/components/error-banner';
import { PasswordField } from '@/components/password-field';
import { Button } from '@/components/ui/button';
import { Icon } from '@/components/ui/icon';
import { Text } from '@/components/ui/text';
import { apiFieldErrors, errorMessage } from '@/lib/api';
import { useAuth } from '@/lib/auth';
import { useKeyboardHeight } from '@/lib/keyboard';
import { ripple } from '@/lib/ripple';
import { toast } from '@/lib/toast';
import { useRouter } from 'expo-router';
import { X } from 'lucide-react-native';
import { useEffect, useState } from 'react';
import {
  Keyboard,
  KeyboardAvoidingView,
  Modal,
  Platform,
  Pressable,
  ScrollView,
  StyleSheet,
  View,
  useWindowDimensions,
} from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

/**
 * In-app account deletion (App Store guideline 5.1.1(v), Google Play account-deletion policy).
 *
 * A bottom sheet, like the review sheet, so it needs no route of its own. It says what goes and
 * what stays, asks for the password (the server checks it) and only then deletes. The disclosures
 * match the privacy policy (lib/legal-content.json) and the public /hapus-akun page.
 */
export function DeleteAccountSheet({
  visible,
  onClose,
}: {
  visible: boolean;
  onClose: () => void;
}) {
  const { deleteAccount } = useAuth();
  const router = useRouter();
  const insets = useSafeAreaInsets();
  const keyboardHeight = useKeyboardHeight();
  const { height: windowHeight } = useWindowDimensions();
  const [password, setPassword] = useState('');
  const [passwordError, setPasswordError] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    if (visible) {
      setPassword('');
      setPasswordError(null);
      setError(null);
      setBusy(false);
    }
  }, [visible]);

  function requestClose() {
    if (!busy) {
      onClose();
    }
  }

  async function confirm() {
    if (busy || password.length === 0) {
      return;
    }
    Keyboard.dismiss();
    setBusy(true);
    setError(null);
    setPasswordError(null);
    try {
      await deleteAccount(password);
    } catch (e) {
      setBusy(false);
      const fieldMessage = apiFieldErrors(e).password?.join(' ') ?? null;
      setPasswordError(fieldMessage);
      setError(fieldMessage ? null : errorMessage(e, 'Akun belum bisa dihapus. Coba lagi nanti'));
      return;
    }

    onClose();
    if (router.canDismiss()) {
      router.dismissTo('/(tabs)');
    } else {
      router.replace('/(tabs)');
    }
    toast.show({ tone: 'success', message: 'Akun sudah dihapus' });
  }

  return (
    <Modal
      visible={visible}
      transparent
      animationType="slide"
      statusBarTranslucent
      navigationBarTranslucent
      onRequestClose={requestClose}>
      <KeyboardAvoidingView
        // Android pads the sheet by useKeyboardHeight() instead (see lib/keyboard.ts).
        enabled={Platform.OS === 'ios'}
        behavior="padding"
        style={styles.fill}>
        <View className="flex-1 justify-end bg-black/50">
          <Pressable
            accessibilityRole="button"
            accessibilityLabel="Tutup"
            onPress={requestClose}
            style={StyleSheet.absoluteFill}
          />
          <View
            className="rounded-t-lg bg-white"
            style={{
              flexShrink: 1,
              maxHeight: windowHeight * 0.92,
              paddingBottom: Math.max(insets.bottom, 16) + keyboardHeight,
            }}>
            <View className="flex-row items-center border-b border-border py-2 pl-4 pr-1">
              <Text
                role="heading"
                aria-level={2}
                className="flex-1 text-[16px] font-semibold text-foreground">
                Hapus akun
              </Text>
              <Pressable
                accessibilityRole="button"
                accessibilityLabel="Tutup"
                onPress={requestClose}
                android_ripple={ripple.icon}
                className="h-11 w-11 items-center justify-center active:opacity-70">
                <Icon as={X} size={18} strokeWidth={1.6} className="text-muted-foreground" />
              </Pressable>
            </View>

            <ScrollView
              style={styles.shrink}
              keyboardShouldPersistTaps="handled"
              contentContainerClassName="px-4 py-4"
              showsVerticalScrollIndicator={false}>
              <Text className="text-[13px] leading-5 text-foreground">
                Akun langsung dihapus dan tidak bisa dikembalikan
              </Text>

              <View className="mt-3 gap-2.5 rounded-md border border-border bg-om-surface px-3.5 py-3">
                <View>
                  <Text className="text-[12px] font-medium text-foreground">Dihapus permanen</Text>
                  <Text className="mt-0.5 text-[12px] leading-4 text-muted-foreground">
                    Data profil, alamat tersimpan, notifikasi, ulasan, keranjang, dan semua sesi
                    masuk di semua perangkat
                  </Text>
                </View>
                <View className="h-px bg-border" />
                <View>
                  <Text className="text-[12px] font-medium text-foreground">Tetap disimpan</Text>
                  <Text className="mt-0.5 text-[12px] leading-4 text-muted-foreground">
                    Riwayat pesanan sebagai catatan transaksi, tidak lagi terhubung ke akun
                  </Text>
                </View>
              </View>

              <View className="mt-4">
                <PasswordField
                  label="Kata sandi saat ini"
                  value={password}
                  onChangeText={(value) => {
                    setPassword(value);
                    setPasswordError(null);
                  }}
                  error={passwordError}
                  autoComplete="current-password"
                  placeholder="Masukkan kata sandi"
                  returnKeyType="done"
                  onSubmitEditing={() => void confirm()}
                />
              </View>
            </ScrollView>

            <View className="border-t border-border px-4 pt-3">
              {error ? <ErrorBanner message={error} className="mx-0 mb-3 mt-0" /> : null}
              <View className="flex-row gap-2">
                <Button
                  variant="outline"
                  disabled={busy}
                  onPress={requestClose}
                  className="min-h-11 flex-1 rounded-md border-border">
                  <Text className="text-[14px] font-medium text-foreground">Batal</Text>
                </Button>
                <Button
                  variant="destructive"
                  loading={busy}
                  disabled={password.length === 0}
                  onPress={() => void confirm()}
                  className="min-h-11 flex-1 rounded-md">
                  <Text className="text-[14px] font-medium">Hapus akun</Text>
                </Button>
              </View>
            </View>
          </View>
        </View>
      </KeyboardAvoidingView>
    </Modal>
  );
}

const styles = StyleSheet.create({
  fill: { flex: 1 },
  shrink: { flexGrow: 0, flexShrink: 1 },
});
