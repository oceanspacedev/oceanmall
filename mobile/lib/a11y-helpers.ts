/**
 * Screen reader helpers without a React Native import, so node can test them
 * (`__tests__/a11y-helpers.test.ts`).
 */

type ElementLike = { props?: { children?: unknown } | null };

function isElement(node: unknown): node is ElementLike {
  return typeof node === 'object' && node !== null && 'props' in node;
}

function collectText(node: unknown): string {
  if (typeof node === 'string' || typeof node === 'number') {
    return String(node);
  }
  if (Array.isArray(node)) {
    // The pieces of one text join as written; sibling elements are separate words.
    return node
      .map((part) => (isElement(part) ? ` ${collectText(part)} ` : collectText(part)))
      .join('');
  }
  if (isElement(node)) {
    return collectText(node.props?.children);
  }

  return '';
}

/**
 * The text a node shows: its strings and numbers through nested elements, in order. Empty for a
 * node whose text is rendered by a component of its own (nothing to read from here).
 */
export function textOf(node: unknown): string {
  return collectText(node).replace(/\s+/g, ' ').trim();
}

type ButtonState = { busy?: boolean; disabled?: boolean };

/**
 * What a button tells VoiceOver / TalkBack: its label, and whether it is disabled or busy.
 *
 * Android does not take "busy" back. React Native writes it into the native view's content
 * description and rewrites that description only when the new state names `busy` AND there is
 * something to write, which is the label (`BaseViewManager.updateViewContentDescription()`).
 * Without a label, a button that was busy once is read as "busy" from then on, in place of its
 * text, also after the same native view moved on to another action ("Pesanan diterima" then
 * "Beli lagi"). So `busy` is always a boolean, never left out, and Android gets it only together
 * with a label.
 */
export function buttonA11y<State extends ButtonState>({
  label,
  busy,
  disabled,
  state,
  platform,
}: {
  label: string;
  busy: boolean;
  disabled: boolean;
  state?: State | null;
  platform: string;
}): {
  accessibilityLabel: string | undefined;
  accessibilityState: Omit<State, 'busy' | 'disabled'> & ButtonState;
} {
  const spoken = label.trim();
  const { busy: _busy, disabled: _disabled, ...rest } = state ?? ({} as State);

  return {
    accessibilityLabel: spoken === '' ? undefined : spoken,
    accessibilityState:
      platform === 'android' && spoken === '' ? { ...rest, disabled } : { ...rest, disabled, busy },
  };
}
