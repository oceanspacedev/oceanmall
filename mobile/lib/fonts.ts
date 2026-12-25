/**
 * The storefront's typeface, Plus Jakarta Sans. React Native picks a weight by family name, so
 * every weight is a family of its own, and `font-normal`, `font-medium` and `font-semibold` set
 * that family (tailwind.config.js repeats these names; app/_layout.tsx loads the files). Never add
 * a `fontWeight`: Android would draw the bold a second time on top of it.
 */
export const FONTS = {
  normal: 'PlusJakartaSans-Regular',
  medium: 'PlusJakartaSans-Medium',
  semibold: 'PlusJakartaSans-SemiBold',
} as const;
