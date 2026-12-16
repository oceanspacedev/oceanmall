import { EmptyState } from '@/components/empty-state';
import { Text } from '@/components/ui/text';
import { useRouter } from 'expo-router';
import type { LucideIcon } from 'lucide-react-native';
import { Pressable } from 'react-native';

/**
 * The body of a screen that needs an account (checkout, orders, notifications, addresses,
 * profile): a soft navy circle with the screen's icon, a headline, one line of why, "Masuk" and a
 * "Daftar" link. Both go to the auth screens with `redirect`, so the customer lands back here
 * afterwards. Render it inside the screen's own `<Screen>`.
 *
 * `redirect` is an internal path such as '/orders' or '/orders?status=unpaid'.
 */
export function LoginPrompt({
  icon,
  title,
  body,
  redirect,
  className,
}: {
  icon: LucideIcon;
  title: string;
  body: string;
  redirect: string;
  /** Overrides the root, for example `bg-om-surface` on a gray page. */
  className?: string;
}) {
  const router = useRouter();

  return (
    <EmptyState
      icon={icon}
      title={title}
      message={body}
      actionLabel="Masuk"
      onAction={() => router.push({ pathname: '/login', params: { redirect } })}
      className={className}>
      <Pressable
        accessibilityRole="button"
        accessibilityLabel="Belum punya akun? Daftar"
        onPress={() => router.push({ pathname: '/register', params: { redirect } })}
        className="mt-2 min-h-11 flex-row flex-wrap items-center justify-center gap-1 px-4 active:opacity-60">
        <Text className="text-[14px] text-muted-foreground">Belum punya akun?</Text>
        <Text className="text-[14px] font-bold text-om-navy">Daftar</Text>
      </Pressable>
    </EmptyState>
  );
}
