import { clsx, type ClassValue } from 'clsx';
import { extendTailwindMerge } from 'tailwind-merge';

// font-medium and its siblings set a font family here (tailwind.config.js), so they and font-mono
// replace each other: the last one wins.
const twMerge = extendTailwindMerge({
  extend: {
    conflictingClassGroups: {
      'font-family': ['font-weight'],
      'font-weight': ['font-family'],
    },
  },
});

export function cn(...inputs: ClassValue[]) {
  return twMerge(clsx(inputs));
}
