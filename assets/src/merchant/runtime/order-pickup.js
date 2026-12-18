import { __, _n, sprintf } from '../../i18n.js';
import { createPointPicker } from '../../point-picker/core/point-picker.js';
import { createBrowserPointPickerView } from '../../point-picker/browser-view.js';
import { createDropoffCityControl } from '../../point-picker/merchant/dropoff-city-control.js';

export const mountOrderPickup = (root, { request, findCities, reload, signal }) => {
  const doc = root.ownerDocument;
  const proposal = doc.createElement('div');
  proposal.className = 'ydwc-order-pickup__proposal';
  proposal.hidden = true;
  const terms = doc.createElement('p');
  terms.setAttribute('role', 'status');
  const save = doc.createElement('button');
  save.type = 'button';
  save.className = 'button button-primary';
  save.textContent = __('Save pickup point', 'yandex-delivery-for-woocommerce');
  const cancel = doc.createElement('button');
  cancel.type = 'button';
  cancel.className = 'button button-link';
  cancel.textContent = __('Cancel', 'yandex-delivery-for-woocommerce');
  proposal.append(terms, save, cancel);
  const review = doc.createElement('div');
  root.append(review, proposal);
  let preview = null;
  let saving = false;
  const workspace = root.closest('[data-ydwc-order-workspace]');
  const suspended = new Set();
  const suspendCreation = () => {
    workspace?.querySelectorAll('[data-ydwc-shipment-action="create"]:enabled').forEach((button) => {
      suspended.add(button);
      button.disabled = true;
    });
  };
  const resumeCreation = () => {
    suspended.forEach((button) => { button.disabled = false; });
    suspended.clear();
  };
  signal.addEventListener('abort', resumeCreation, { once: true });
  const picker = createPointPicker({
    pickup: {
      pointSource: {
        search: async ({ geo_id }) => (await request({ operation: 'search', geo_id })).points,
      },
      selectionSink: async (point) => {
        if (saving) throw new Error('busy');
        const result = await request({ operation: 'preview', point_id: point.id });
        if (signal.aborted || result.point_id !== point.id || !result.confirmation) throw new Error('invalid_preview');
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
          notice].join(' · ');
        suspendCreation();
        proposal.hidden = false;
        save.disabled = result.blocked;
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
  picker.mount(review);
  const trigger = review.querySelector('.ydwc-point-picker__choose');
  trigger.classList.add('button');
  workspace?.querySelectorAll('a[href="#ydwc-order-pickup"]').forEach((link) => {
    link.addEventListener('click', (event) => {
      event.preventDefault();
      trigger.click();
    }, { signal });
  });
  cancel.addEventListener('click', () => {
    preview = null;
    proposal.hidden = true;
    resumeCreation();
    picker.restoreSelection(null);
    trigger.focus();
  }, { signal });
  save.addEventListener('click', async () => {
    if (!preview || preview.blocked || saving) return;
    saving = true;
    trigger.disabled = cancel.disabled = save.disabled = true;
    try {
      const result = await request({
        operation: 'save', point_id: preview.point_id, confirmation: preview.confirmation,
      });
      if (result.saved !== true) throw new Error('save_failed');
      if (!signal.aborted) reload();
    } catch (_) {
      if (signal.aborted) return;
      preview = null;
      saving = false;
      trigger.disabled = cancel.disabled = false;
      terms.textContent = __('Could not confirm the pickup point. Reload the order and check the delivery details.', 'yandex-delivery-for-woocommerce');
    }
  }, { signal });
  return picker;
};
