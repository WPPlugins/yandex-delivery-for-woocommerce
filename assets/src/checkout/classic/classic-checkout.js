import { __ } from '../../i18n.js';

/**
 * Binds the shared point picker to Classic Checkout without emitting checkout
 * update events. Endpoint responses, rather than browser request values, are
 * the sole source of the rendered selection snapshot.
 */
export function createClassicCheckoutAdapter({ selectionEndpoint, renderFragment, renderGroup = () => {}, requiresPickup = () => true, isConnected = () => true, eventTarget = null, form = null, onError = () => {}, onQuoteRevalidated = () => {}, onPaymentMethodChanged = () => {} }) {
  if (!selectionEndpoint || typeof renderFragment !== 'function' || typeof renderGroup !== 'function') {
    throw new TypeError('A selection endpoint and fragment/group renderers are required.');
  }

  let selection = null;
  let mounted = false;
  let refreshPromise = null;
  let pendingWriteRevision = null;
  let lifecycleRevision = 0;

  const applyResponse = (response, revision = lifecycleRevision) => {
    const nextSelection = response && response.selection ? response.selection : null;
    if (revision !== lifecycleRevision) return nextSelection;
    selection = nextSelection;
    if (response && Object.prototype.hasOwnProperty.call(response, 'group')) renderGroup(response.group);
    renderFragment(selection);
    if (response?.quote_revalidated === true) onQuoteRevalidated();
    return selection;
  };

  const refresh = () => {
    // A Woo fragment refresh must not supersede a pending select or reset.
    if (!isConnected() || pendingWriteRevision === lifecycleRevision) return Promise.resolve(null);
    if (!refreshPromise) {
      const revision = lifecycleRevision;
      const pending = Promise.resolve(selectionEndpoint.read())
        .then((response) => applyResponse(response, revision))
		.catch((error) => {
          if (revision !== lifecycleRevision) return null;
          selection = null;
          renderFragment(null);
          onError(error);
          return null;
        })
        .finally(() => { if (refreshPromise === pending) refreshPromise = null; });
      refreshPromise = pending;
    }
    return refreshPromise;
  };

  const writeSelection = async (operation, request) => {
    const revision = ++lifecycleRevision;
    pendingWriteRevision = revision;
    refreshPromise = null;
    try {
      return applyResponse(await selectionEndpoint[operation](request), revision);
    } finally {
      if (pendingWriteRevision === revision) pendingWriteRevision = null;
    }
  };

  const onCheckoutChanged = () => { void refresh(); };
  const onPaymentChanged = () => {
    if (!isConnected()) return;
    // Woo 7.3 does not recalculate delivery when only payment changes. Do not
    // let the old pickup evidence remain submittable during that refresh.
    lifecycleRevision += 1;
    refreshPromise = null;
    selection = null;
    renderFragment(null);
    onPaymentMethodChanged();
  };
  const onSubmit = (event) => {
    if (requiresPickup() && (!selection || pendingWriteRevision !== null)) {
      event.preventDefault();
      const error = new Error(__('Select a pickup point before placing your order.', 'yandex-delivery-for-woocommerce'));
      error.code = 'pickup_point_required';
      onError(error);
    }
  };

  return Object.freeze({
    select: (request) => writeSelection('select', request),
    reset: (request) => writeSelection('reset', request),
    refresh,
    getSelection: () => selection,
    isSelectionPending: () => pendingWriteRevision !== null,
    mount() {
      if (mounted) return;
      if (!eventTarget) throw new TypeError('An event target is required to mount Classic checkout.');
      mounted = true;
      ['updated_checkout', 'updated_cart_totals', 'updated_shipping_method', 'country_to_state_changed'].forEach((name) => eventTarget.addEventListener(name, onCheckoutChanged));
      eventTarget.addEventListener('payment_method_selected', onPaymentChanged);
      if (form) form.addEventListener('submit', onSubmit);
      void refresh();
    },
    destroy() {
      if (!mounted) return;
      mounted = false;
      lifecycleRevision += 1;
      ['updated_checkout', 'updated_cart_totals', 'updated_shipping_method', 'country_to_state_changed'].forEach((name) => eventTarget.removeEventListener(name, onCheckoutChanged));
      eventTarget.removeEventListener('payment_method_selected', onPaymentChanged);
      if (form) form.removeEventListener('submit', onSubmit);
    },
  });
}
