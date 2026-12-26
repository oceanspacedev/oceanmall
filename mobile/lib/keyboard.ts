import { useCallback, useEffect, useState, type RefObject } from 'react';
import { Keyboard, Platform, type ScrollView } from 'react-native';

/**
 * Height of the open software keyboard in dp (0 when closed), Android only (always 0 on iOS).
 *
 * For bottom sheets in a full-screen Modal (`statusBarTranslucent` + `navigationBarTranslucent`):
 * pad the sheet by `insets.bottom + useKeyboardHeight()` instead of wrapping it in a
 * KeyboardAvoidingView. On Android edge-to-edge the "keyboard hidden" event reports `screenY` at
 * the top of the navigation bar, so KeyboardAvoidingView (which measures from `screenY`) keeps a
 * phantom keyboard after it closes and the sheet floats with a gap above the nav bar. `height`
 * is reliable (0 when hidden), and the keyboard sits on top of the nav bar inset.
 */
export function useKeyboardHeight(): number {
  const [height, setHeight] = useState(0);

  useEffect(() => {
    if (Platform.OS !== 'android') {
      return;
    }
    const show = Keyboard.addListener('keyboardDidShow', (event) =>
      setHeight(Math.max(0, event.endCoordinates.height))
    );
    const hide = Keyboard.addListener('keyboardDidHide', () => setHeight(0));
    return () => {
      show.remove();
      hide.remove();
    };
  }, []);

  return height;
}

/** Long enough for the form to make room for the keyboard that just opened (Android pads it after). */
const FORM_MAKES_ROOM_MS = 150;
/** A keyboard that was closing when the next field took the focus is back within this. */
const KEYBOARD_REOPENS_MS = 1000;

/**
 * `onFocus` for the last field of a form: brings the message and the button under it above the
 * keyboard. The scroll view itself only keeps the field in sight, and the bar over the iOS number
 * pads lets a button shine through that it does not let anyone press.
 *
 * It waits for the keyboard itself, not for a fixed time after the tap: the form has no room to
 * scroll into before the keyboard is there, and a keyboard that came late left the button behind it.
 */
export function useShowFormEnd(scrollRef: RefObject<ScrollView | null>): () => void {
  return useCallback(() => {
    const showEnd = () =>
      setTimeout(() => scrollRef.current?.scrollToEnd({ animated: true }), FORM_MAKES_ROOM_MS);
    const opened = Keyboard.addListener('keyboardDidShow', () => {
      opened.remove();
      showEnd();
    });
    if (Keyboard.isVisible()) {
      // Open from the field before this one (no event may follow), or still closing (one does).
      showEnd();
      setTimeout(() => opened.remove(), KEYBOARD_REOPENS_MS);
    }
  }, [scrollRef]);
}
