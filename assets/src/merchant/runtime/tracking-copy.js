import { __ } from '../../i18n.js';

export const bindTrackingCopy = (root, signal) => {
  root.querySelectorAll('[data-ydwc-copy-tracking]').forEach((button) => {
    button.addEventListener('click', async () => {
      const tracking = button.closest('[data-ydwc-tracking]');
      const number = tracking?.querySelector('[data-ydwc-tracking-number]');
      const status = tracking?.querySelector('[data-ydwc-copy-status]');
      if (!number || !status || button.disabled) return;
      button.disabled = true;
      const documentRef = button.ownerDocument;
      try {
        await documentRef.defaultView.navigator.clipboard.writeText(number.textContent);
        if (!signal.aborted) status.textContent = __('Tracking number copied.', 'yandex-delivery-for-woocommerce');
      } catch (_) {
        if (signal.aborted) return;
        const range = documentRef.createRange();
        range.selectNodeContents(number);
        const selection = documentRef.defaultView.getSelection();
        selection.removeAllRanges();
        selection.addRange(range);
        status.textContent = __('Copy the selected tracking number manually.', 'yandex-delivery-for-woocommerce');
      } finally {
        button.disabled = false;
      }
    }, { signal });
  });
};
