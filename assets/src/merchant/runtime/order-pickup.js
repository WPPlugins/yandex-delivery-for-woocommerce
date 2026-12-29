import { __, _n, sprintf } from '../../i18n.js';
import { createPointPicker } from '../../point-picker/core/point-picker.js';
import { createBrowserPointPickerView } from '../../point-picker/browser-view.js';
import { createDropoffCityControl } from '../../point-picker/merchant/dropoff-city-control.js';

export const mountOrderPickup = (root, { request, findCities, reload, signal, setQuotePending }) => {
  const doc = root.ownerDocument;
  const proposal = doc.createElement('div');
  proposal.className = 'ydwc-order-pickup__proposal';
  proposal.hidden = true;
  const terms = doc.createElement('p');
  terms.setAttribute('role', 'status');
  const save = doc.createElement('button');
  save.type = 'button';
  save.className = 'button button-primary';
  const cancel = doc.createElement('button');
  cancel.type = 'button';
  cancel.className = 'button button-link';
  cancel.textContent = __('Cancel', 'yandex-delivery-for-woocommerce');
  proposal.append(terms, save, cancel);
  const review = doc.createElement('div');
  root.append(review, proposal);
  let preview = null;
  let saving = false;
  let previewGeneration = 0;
  const workspace = root.closest('[data-ydwc-order-workspace]');
  const suspendCreation = () => setQuotePending(true);
  const resumeCreation = () => setQuotePending(saving);
  signal.addEventListener('abort', () => setQuotePending(false), { once: true });
  const hasUnsavedPacking = () => Boolean(workspace?.querySelector('[data-ydwc-unsaved="1"]'));
  const clearPreview = () => {
    previewGeneration += 1;
    preview = null;
    proposal.hidden = true;
    save.hidden = false;
    save.disabled = saving;
    cancel.disabled = saving;
    trigger.disabled = saving || hasUnsavedPacking();
    resumeCreation();
  };
  const showPreview = (result, recalculated) => {
    save.textContent = recalculated
      ? __('Confirm delivery quote', 'yandex-delivery-for-woocommerce')
      : __('Save pickup point', 'yandex-delivery-for-woocommerce');
    preview = result;
    const eta = Number.isInteger(result.days)
      ? sprintf(_n('%d day', '%d days', result.days, 'yandex-delivery-for-woocommerce'), result.days)
      : __('Delivery time to be confirmed', 'yandex-delivery-for-woocommerce');
    const payment = result.postpaid
      ? __('Payment at pickup', 'yandex-delivery-for-woocommerce')
      : __('No payment at pickup', 'yandex-delivery-for-woocommerce');
    const notice = result.blocked
      ? sprintf(__('Cannot save. Delivery payable at pickup would change to %s.', 'yandex-delivery-for-woocommerce'), result.price)
      : __('The order total will not change.', 'yandex-delivery-for-woocommerce');
    terms.textContent = [result.address, eta, payment,
      sprintf(__('Delivery in the order (before tax) %s', 'yandex-delivery-for-woocommerce'), result.order_charge),
      sprintf(__('Yandex Delivery estimate %s', 'yandex-delivery-for-woocommerce'), result.estimate),
      notice,
      result.repacked && !result.blocked
        ? __('Order items changed. Confirm to replace incompatible manual packages with automatic packing.', 'yandex-delivery-for-woocommerce')
        : '',
    ].filter(Boolean).join(' · ');
    suspendCreation();
    proposal.hidden = false;
    save.disabled = result.blocked;
  };
  const picker = createPointPicker({
    pickup: {
      pointSource: {
        search: async ({ geo_id }) => (await request({ operation: 'search', geo_id })).points,
      },
      selectionSink: async (point) => {
        if (saving) throw new Error('busy');
        const generation = ++previewGeneration;
        const result = await request({ operation: 'preview', point_id: point.id });
        if (
          signal.aborted
          || generation !== previewGeneration
          || result.point_id !== point.id
          || !result.confirmation
        ) throw new Error('invalid_preview');
        showPreview(result, false);
      },
    },
  }, {
    viewFactory: createBrowserPointPickerView({
      labels: {
        choose: root.dataset.selected === '1'
          ? __('Change pickup point', 'yandex-delivery-for-woocommerce')
          : __('Choose pickup point', 'yandex-delivery-for-woocommerce'),
        saving: __('Updating delivery price and time…', 'yandex-delivery-for-woocommerce'),
      },
      dialogMode: true,
      resetEnabled: false,
      mapEnabled: Boolean(root.dataset.mapsKey),
      mapsBrowserKey: root.dataset.mapsKey,
      pinBaseUrl: root.dataset.pins,
      searchScope: 'catalog',
      catalogControls: createDropoffCityControl({ findCities, initialCity: root.dataset.city, pickup: true }),
      listPageSize: 50,
      onSelectionCommitted: () => (save.disabled ? cancel : save).focus(),
    }),
  });
  review.hidden = root.dataset.requoteOnly === '1';
  picker.mount(review);
  const trigger = review.querySelector('.ydwc-point-picker__choose');
  trigger.classList.add('button');
  let returnFocus = trigger;
  workspace?.addEventListener('ydwc:packing-changed', () => {
    clearPreview();
    const dirty = hasUnsavedPacking();
    workspace.querySelectorAll('[data-ydwc-requote]').forEach((button) => { button.disabled = dirty; });
  }, { signal });
  root.addEventListener('ydwc:recalculate', async (event) => {
    if (saving || hasUnsavedPacking() || root.dataset.selected !== '1') return;
    if (!proposal.hidden) {
      (save.disabled ? cancel : save).focus();
      return;
    }
    returnFocus = event.detail;
    clearPreview();
    const generation = previewGeneration;
    suspendCreation();
    proposal.hidden = false;
    terms.textContent = __('Updating delivery price and time…', 'yandex-delivery-for-woocommerce');
    trigger.disabled = cancel.disabled = save.disabled = true;
    save.hidden = true;
    try {
      const result = await request({ operation: 'recalculate' });
      if (signal.aborted || generation !== previewGeneration) return;
      if (!result.point_id || !result.confirmation) throw new Error('invalid_preview');
      showPreview(result, true);
      save.hidden = false;
    } catch (_) {
      if (signal.aborted || generation !== previewGeneration) return;
      terms.textContent = __('Could not recalculate delivery. Check the package and try selecting the pickup point again.', 'yandex-delivery-for-woocommerce');
    } finally {
      if (!signal.aborted && generation === previewGeneration) {
        cancel.disabled = false;
        (save.disabled ? cancel : save).focus();
      }
    }
  }, { signal });
  workspace?.querySelectorAll('a[href="#ydwc-order-pickup"]').forEach((link) => {
    link.addEventListener('click', (event) => {
      event.preventDefault();
      trigger.click();
    }, { signal });
  });
  cancel.addEventListener('click', () => {
    clearPreview();
    picker.restoreSelection(null);
    (returnFocus.isConnected ? returnFocus : trigger).focus();
    returnFocus = trigger;
  }, { signal });
  save.addEventListener('click', async () => {
    if (!preview || preview.blocked || saving) return;
    const generation = previewGeneration;
    saving = true;
    trigger.disabled = cancel.disabled = save.disabled = true;
    let saved = false;
    try {
      const result = await request({
        operation: 'save', point_id: preview.point_id, confirmation: preview.confirmation,
      });
      saved = result.saved === true;
    } catch (_) {
      // Only a failure for the current proposal belongs in the order panel.
    }
    if (signal.aborted) return;
    saving = false;
    if (generation !== previewGeneration) {
      trigger.disabled = hasUnsavedPacking();
      resumeCreation();
      return;
    }
    clearPreview();
    if (saved) {
      reload();
    } else {
      terms.textContent = __('Could not confirm the pickup point. Reload the order and check the delivery details.', 'yandex-delivery-for-woocommerce');
      proposal.hidden = false;
      save.disabled = true;
    }
  }, { signal });
  return picker;
};
