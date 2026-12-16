import { useEffect, useRef } from 'react';

const FOCUSABLE = [
  'a[href]',
  'button:not([disabled])',
  'input:not([disabled])',
  'select:not([disabled])',
  'textarea:not([disabled])',
  '[tabindex]:not([tabindex="-1"])',
].join(',');

/**
 * Focus handling for a modal dialog: focus moves into it once when it opens,
 * Tab and Shift+Tab stay inside it, Escape closes it, and focus returns to
 * whatever opened it when it closes.
 *
 * @param {{current: HTMLElement|null}} ref The dialog element.
 * @param {Function} onClose Called when Escape is pressed. May change on every render.
 */
export default function useDialogFocus(ref, onClose) {
  const onCloseRef = useRef(onClose);

  useEffect(() => {
    onCloseRef.current = onClose;
  }, [onClose]);

  useEffect(() => {
    const dialog = ref.current;
    if (!dialog) return undefined;

    const opener = document.activeElement;
    dialog.focus();

    const cycle = (event) => {
      const items = Array.from(dialog.querySelectorAll(FOCUSABLE));
      if (items.length === 0) {
        event.preventDefault();
        return;
      }
      const first = items[0];
      const last = items[items.length - 1];
      const active = document.activeElement;

      if (event.shiftKey && (active === first || active === dialog)) {
        event.preventDefault();
        last.focus();
      } else if (!event.shiftKey && active === last) {
        event.preventDefault();
        first.focus();
      }
    };

    const handleKeyDown = (event) => {
      if (event.key === 'Escape') {
        event.stopPropagation();
        onCloseRef.current();
      } else if (event.key === 'Tab') {
        cycle(event);
      }
    };

    // Focus can still leave by other means (a screen reader's virtual cursor,
    // a script); bring it back.
    const handleFocusIn = (event) => {
      if (!dialog.contains(event.target)) {
        dialog.focus();
      }
    };

    document.addEventListener('keydown', handleKeyDown);
    document.addEventListener('focusin', handleFocusIn);

    return () => {
      document.removeEventListener('keydown', handleKeyDown);
      document.removeEventListener('focusin', handleFocusIn);
      if (opener instanceof HTMLElement && document.contains(opener)) {
        opener.focus();
      }
    };
  }, [ref]);
}
