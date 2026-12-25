import { cn } from '@/lib/utils';
import { Slot } from '@rn-primitives/slot';
import { cva, type VariantProps } from 'class-variance-authority';
import * as React from 'react';
import { PixelRatio, Platform, Text as RNText, type Role } from 'react-native';

const textVariants = cva(
  cn(
    'font-normal text-base text-foreground',
    Platform.select({
      web: 'select-text',
    })
  ),
  {
    variants: {
      variant: {
        default: '',
        h1: cn(
          'text-center font-semibold text-2xl',
          Platform.select({ web: 'scroll-m-20 text-balance' })
        ),
        h2: cn(
          'border-b border-border pb-2 font-medium text-2xl',
          Platform.select({ web: 'scroll-m-20 first:mt-0' })
        ),
        h3: cn('font-medium text-2xl', Platform.select({ web: 'scroll-m-20' })),
        h4: cn('font-medium text-xl', Platform.select({ web: 'scroll-m-20' })),
        p: 'mt-3 leading-7 sm:mt-6',
        blockquote: 'mt-4 border-l-2 pl-3 sm:mt-6 sm:pl-6',
        code: cn('relative rounded bg-muted px-[0.3rem] py-[0.2rem] font-mono text-sm'),
        lead: 'text-xl text-muted-foreground',
        large: 'font-medium text-base',
        small: 'font-medium text-sm leading-none',
        muted: 'text-sm text-muted-foreground',
      },
    },
    defaultVariants: {
      variant: 'default',
    },
  }
);

type TextVariantProps = VariantProps<typeof textVariants>;

type TextVariant = NonNullable<TextVariantProps['variant']>;

const ROLE: Partial<Record<TextVariant, Role>> = {
  h1: 'heading',
  h2: 'heading',
  h3: 'heading',
  h4: 'heading',
  blockquote: Platform.select({ web: 'blockquote' as Role }),
  code: Platform.select({ web: 'code' as Role }),
};

const ARIA_LEVEL: Partial<Record<TextVariant, string>> = {
  h1: '1',
  h2: '2',
  h3: '3',
  h4: '4',
};

/**
 * Android 14 enlarges small sizes more than large ones, line heights included: at a system font
 * scale of 1.3 and up a 28 sp line is too low for its 20 sp text and cuts the tails of g and j.
 * There the font sets its own line height.
 */
const OWN_LINE_HEIGHT = { lineHeight: undefined };

function linesTooLow(): boolean {
  return Platform.OS === 'android' && PixelRatio.getFontScale() > 1.15;
}

const TextClassContext = React.createContext<string | undefined>(undefined);

function Text({
  className,
  asChild = false,
  variant = 'default',
  style,
  ...props
}: React.ComponentProps<typeof RNText> &
  React.RefAttributes<typeof RNText> &
  TextVariantProps & {
    asChild?: boolean;
  }) {
  const textClass = React.useContext(TextClassContext);
  const Component = asChild ? Slot : RNText;
  return (
    <Component
      className={cn(textVariants({ variant }), textClass, className)}
      role={variant ? ROLE[variant] : undefined}
      aria-level={variant ? ARIA_LEVEL[variant] : undefined}
      // Honour the system font size up to 1.5x, then stop so layouts do not break.
      // Chrome (tab bar, badges, headers) passes a lower cap such as 1.2.
      maxFontSizeMultiplier={1.5}
      style={linesTooLow() ? [OWN_LINE_HEIGHT, style] : style}
      {...props}
    />
  );
}

export { Text, TextClassContext };
