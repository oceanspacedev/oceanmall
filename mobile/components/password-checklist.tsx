import { Icon } from '@/components/ui/icon';
import { Text } from '@/components/ui/text';
import { PASSWORD_HINT, passwordMeetsRules } from '@/lib/password-rules';
import { cn } from '@/lib/utils';
import { Circle, CircleCheck } from 'lucide-react-native';
import { View } from 'react-native';

export type ChecklistRow = { key: string; label: string; met: boolean };

/**
 * Live checklist of the password policy under a "new password" field. Each row says whether it is
 * met in words as well as colour (a ticked or an empty circle, and "terpenuhi" / "belum terpenuhi" for
 * screen readers). `extra` adds screen-specific rows, such as "different from the current one".
 */
export function PasswordChecklist({ value, extra }: { value: string; extra?: ChecklistRow[] }) {
  const rows: ChecklistRow[] = [
    { key: 'length', label: PASSWORD_HINT, met: passwordMeetsRules(value) },
    ...(extra ?? []),
  ];

  return (
    <View className="gap-1">
      {rows.map((row) => (
        <View
          key={row.key}
          accessible
          accessibilityLabel={`${row.label}: ${row.met ? 'terpenuhi' : 'belum terpenuhi'}`}
          className="flex-row items-center gap-2">
          <Icon
            as={row.met ? CircleCheck : Circle}
            size={16}
            className={row.met ? 'text-om-success' : 'text-muted-foreground'}
          />
          <Text
            accessible={false}
            className={cn('text-xs', row.met ? 'text-om-success' : 'text-muted-foreground')}>
            {row.label}
          </Text>
        </View>
      ))}
    </View>
  );
}
