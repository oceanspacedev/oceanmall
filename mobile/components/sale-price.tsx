import { Badge } from '@/components/ui/badge';
import { Text } from '@/components/ui/text';
import { discountPercent, formatMoney } from '@/lib/format';
import { cn } from '@/lib/utils';
import { View } from 'react-native';

/**
 * Price block for cards and the product page: the price in navy as on the web, the struck-through
 * original price and, on request, the "-NN%" chip. The percent chip keeps ASCII on purpose so it
 * reads the same in every font.
 */
export function SalePrice({
  price,
  compare,
  currency = 'IDR',
  size = 'card',
  showPercent = false,
}: {
  price?: number | null;
  compare?: number | null;
  currency?: string;
  size?: 'card' | 'detail';
  showPercent?: boolean;
}) {
  const unpriced = price == null || price <= 0;
  const off = unpriced ? 0 : discountPercent(price, compare);
  const detail = size === 'detail';

  return (
    <View>
      <View className="flex-row flex-wrap items-baseline gap-2">
        <Text
          className={cn(
            unpriced ? 'font-medium text-muted-foreground' : 'font-semibold',
            detail ? (unpriced ? 'text-base' : 'text-2xl') : unpriced ? 'text-xs' : 'text-sm',
            !unpriced && 'text-om-navy'
          )}
          numberOfLines={1}
          adjustsFontSizeToFit={!unpriced}>
          {unpriced ? 'Harga belum tersedia' : formatMoney(price, currency)}
        </Text>
        {off && showPercent ? (
          <Badge variant="sale">
            <Text className="font-medium text-xs">-{off}%</Text>
          </Badge>
        ) : null}
      </View>
      {off ? (
        <Text
          accessibilityLabel={`Harga sebelum diskon ${formatMoney(compare, currency)}`}
          className={cn('text-muted-foreground line-through', detail ? 'text-sm' : 'text-xs')}
          numberOfLines={1}
          adjustsFontSizeToFit>
          {formatMoney(compare, currency)}
        </Text>
      ) : null}
    </View>
  );
}
