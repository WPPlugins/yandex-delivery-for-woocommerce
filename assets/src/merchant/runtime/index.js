import {
  createMerchantDropoffWidget,
  merchantDropoffPoint,
} from '../../point-picker/merchant/dropoff-widget.js';
import { createMerchantDropoffStorage } from '../../point-picker/merchant/dropoff-source.js';
import { createDropoffCityControl } from '../../point-picker/merchant/dropoff-city-control.js';
import { createBrowserPointPickerView } from '../../point-picker/browser-view.js';
import {
  merchantBootErrorCode,
  merchantDocumentDownloadLabel,
  merchantDocumentPrintLabel,
  merchantDropoffLabels,
  merchantFailureMessage,
  merchantOperationMessage,
  merchantOperationState,
  merchantPickupTotals,
  merchantPendingMessage,
  merchantShipmentContinuationMessage,
  merchantShipmentPendingRefreshState,
  merchantShipmentPendingRefreshStep,
  merchantShipmentUpdatedMessage,
} from './messages.js';
import { bindPlaceEditor, placePlanPayload } from './place-editor.js';
import { __ } from '../../i18n.js';
import { mountOrderPickup } from './order-pickup.js';
import { bindTrackingCopy } from './tracking-copy.js';
import '../../point-picker/browser-view.css';
import './merchant.css';

const ACTIONS = Object.freeze({
  create: 'yandex_delivery_shipment_create',
  continue: 'yandex_delivery_shipment_continue',
  retry: 'yandex_delivery_shipment_retry',
  cancel: 'yandex_delivery_shipment_cancel',
  refresh: 'yandex_delivery_shipment_refresh',
  warehouse: 'yandex_delivery_warehouse',
  courier: 'yandex_delivery_courier_pickup',
  document: 'yandex_delivery_document',
  places: 'yandex_delivery_places',
  order_pickup: 'yandex_delivery_order_pickup',
});

const nonBlank = (value) => typeof value === 'string' && value.trim() !== '';
class MerchantRequestError extends Error {
  constructor(code = 'merchant_request_failed', availability = null) {
    super(code);
    this.name = 'MerchantRequestError';
    this.code = code;
    this.availability = availability;
  }
}
const sameOriginUrl = (value, locationRef) => {
  const url = new URL(value, locationRef.href);
  if (!['http:', 'https:'].includes(url.protocol) || url.origin !== locationRef.origin || url.username || url.password) {
    throw new TypeError('Merchant URL must use the current origin.');
  }
  return url;
};

const validateConfig = (value, locationRef = window.location) => {
  if (!value || value.schema_version !== 1 || !value.action_nonces || typeof value.action_nonces !== 'object') {
    throw new TypeError('Merchant configuration is invalid.');
  }
  const actionNonces = Object.freeze({ ...value.action_nonces });
  if (!nonBlank(value.rest_nonce) || Object.keys(ACTIONS).some((name) => !['continue', 'order_pickup'].includes(name) && !nonBlank(actionNonces[name]))) {
    throw new TypeError('Merchant nonces are incomplete.');
  }
  const dropoffRoutes = value.dropoff_routes;
  if (!dropoffRoutes || ['cities', 'search', 'resolve', 'assign', 'reset'].some((name) => !nonBlank(dropoffRoutes[name]))) {
    throw new TypeError('Merchant drop-off routes are incomplete.');
  }
  return Object.freeze({
    ajaxUrl: sameOriginUrl(value.ajax_url, locationRef),
    restRoot: sameOriginUrl(value.rest_root, locationRef),
    location: Object.freeze({ href: locationRef.href, origin: locationRef.origin }),
    restNonce: value.rest_nonce,
    actionNonces,
    dropoffRoutes: Object.freeze({ ...dropoffRoutes }),
  });
};

const safeJson = async (response) => {
  let body;
  try { body = await response.json(); } catch (_) { throw new Error('invalid_merchant_response'); }
  if (!body || typeof body !== 'object' || Array.isArray(body)) throw new MerchantRequestError();
  if (Object.prototype.hasOwnProperty.call(body, 'success')) {
    if (body.success !== true || !body.data || typeof body.data !== 'object' || Array.isArray(body.data)) {
      const data = body.data && typeof body.data === 'object' && !Array.isArray(body.data) ? body.data : {};
      throw new MerchantRequestError(nonBlank(data.error_code) ? data.error_code : 'merchant_request_failed', data.availability || null);
    }
    if (!response.ok) throw new MerchantRequestError();
    return body.data;
  }
  if (!response.ok) throw new MerchantRequestError(nonBlank(body.error_code) ? body.error_code : 'merchant_request_failed');
  return body;
};

const ajax = (config, operation, payload, fetchImpl, signal) => {
  const action = ACTIONS[operation];
  if (!action) throw new TypeError('Unknown merchant action.');
  const body = new URLSearchParams();
  body.set('action', action);
  body.set('nonce', config.actionNonces[operation]);
  Object.entries(payload || {}).forEach(([key, value]) => {
    if (value !== undefined && value !== null) body.set(key, typeof value === 'object' ? JSON.stringify(value) : String(value));
  });
  return fetchImpl(config.ajaxUrl.href, {
    method: 'POST',
    signal,
    credentials: 'same-origin',
    headers: { Accept: 'application/json', 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8', 'X-WP-Nonce': config.restNonce },
    body: body.toString(),
  }).then(safeJson);
};

const rest = (config, route, payload, fetchImpl) => fetchImpl(
  sameOriginUrl(route, config.location).href,
  {
    method: 'POST',
    credentials: 'same-origin',
    headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-WP-Nonce': config.restNonce },
    body: JSON.stringify({ ...payload, nonce: config.actionNonces.warehouse }),
  },
).then(safeJson);

const operationPayload = (container) => {
  const result = {};
  const append = (key, value) => {
    if (key === 'nonce' || key === '_wpnonce') return;
    if (key.endsWith('[]')) {
      const normalized = key.slice(0, -2);
      if (!Array.isArray(result[normalized])) result[normalized] = [];
      result[normalized].push(value);
    } else result[key] = value;
  };
  container.querySelectorAll('[data-ydwc-payload-field]').forEach((field) => {
    const key = field.dataset.ydwcPayloadField;
    if (field.disabled || !nonBlank(key)) return;
    if (['checkbox', 'radio'].includes(field.type) && !field.checked) return;
    if (field.tagName === 'SELECT' && field.multiple) {
      [...field.selectedOptions].forEach((option) => append(key, option.value));
      return;
    }
    append(key, field.value);
  });
  return result;
};

const bindPickupWarehouseSelection = (root) => {
  const container = root.querySelector('[data-ydwc-pickup-batch-form]');
  if (!container) return;
  const warehouse = container.querySelector('[data-ydwc-pickup-warehouse-select]');
  const candidates = [...container.querySelectorAll('input[data-ydwc-pickup-station]')];
  const rows = [...container.querySelectorAll('[data-ydwc-pickup-candidate-row]')];
  const candidateFieldset = container.querySelector('[data-ydwc-pickup-candidates]');
  const operation = container.querySelector('[data-ydwc-payload-field="operation"]');
  const date = container.querySelector('[data-ydwc-payload-field="date"]');
  const interval = container.querySelector('[data-ydwc-payload-field="interval"]');
  const slot = container.querySelector('[data-ydwc-courier-slot]');
  const slotField = container.querySelector('[data-ydwc-courier-slot-field]');
  const totals = container.querySelector('[data-ydwc-pickup-server-totals]');
  const submit = container.querySelector('[data-ydwc-submit]');
  const result = root.querySelector('[data-ydwc-merchant-result]');
  if (!warehouse || !operation || !date || !interval || !submit) return;

  const resetOptions = () => {
    operation.value = 'options';
    date.value = '';
    date.disabled = true;
    interval.value = '';
    interval.disabled = true;
    if (slot) {
      slot.replaceChildren();
      slot.disabled = true;
    }
    if (slotField) slotField.hidden = true;
    if (totals) totals.textContent = '';
    if (nonBlank(submit.dataset.ydwcOptionsLabel)) submit.textContent = submit.dataset.ydwcOptionsLabel;
    if (result) {
      result.hidden = true;
      result.classList.remove('notice-info', 'notice-success', 'notice-warning', 'notice-error');
      const message = result.querySelector('[data-ydwc-merchant-message]');
      if (message) message.textContent = '';
    }
    delete root.dataset.state;
  };
  const synchronize = () => {
    const stationId = warehouse.value;
    if (candidateFieldset) candidateFieldset.hidden = stationId === '';
    rows.forEach((row) => {
      row.hidden = stationId === '' || row.dataset.ydwcPickupStation !== stationId;
    });
    candidates.forEach((candidate) => {
      const selectedWarehouse = stationId !== '' && candidate.dataset.ydwcPickupStation === stationId;
      if (!selectedWarehouse) candidate.checked = false;
      candidate.disabled = !selectedWarehouse;
    });
    submit.disabled = stationId === '' || !candidates.some((candidate) => candidate.checked && !candidate.disabled);
  };
  warehouse.addEventListener('change', () => {
    resetOptions();
    synchronize();
  });
  candidates.forEach((candidate) => candidate.addEventListener('change', () => {
    resetOptions();
    synchronize();
  }));
  resetOptions();
  synchronize();
};

const applyCourierOptions = (container, response) => {
  if (!Array.isArray(response.options) || response.options.length === 0) {
    throw new MerchantRequestError('courier_no_options');
  }
  const select = container.querySelector('[data-ydwc-courier-slot]');
  const date = container.querySelector('[data-ydwc-payload-field="date"]');
  const interval = container.querySelector('[data-ydwc-payload-field="interval"]');
  const operation = container.querySelector('[data-ydwc-payload-field="operation"]');
  const field = container.querySelector('[data-ydwc-courier-slot-field]');
  const submit = container.querySelector('[data-ydwc-submit]');
  if (!select || !date || !interval || !operation || !submit) throw new MerchantRequestError();
  const totals = container.querySelector('[data-ydwc-pickup-server-totals]')
    || container.closest('[data-ydwc-merchant-panel]')?.querySelector('[data-ydwc-pickup-server-totals]');
  if (
    totals
    && Number.isInteger(response.shipment_count)
    && Number.isInteger(response.weight_g)
    && nonBlank(response.volume_m3)
  ) {
    totals.textContent = merchantPickupTotals(response.shipment_count, response.weight_g, response.volume_m3);
  }
  const options = response.options.map((option) => {
    if (!option || !nonBlank(option.date) || !nonBlank(option.interval)) throw new MerchantRequestError();
    return Object.freeze({ date: option.date, interval: option.interval });
  });
  select.replaceChildren(...options.map((option, index) => {
    const node = select.ownerDocument.createElement('option');
    node.value = String(index);
    node.textContent = `${option.date}, ${option.interval}`;
    return node;
  }));
  const synchronize = () => {
    const option = options[Number(select.value)] || options[0];
    date.value = option.date;
    interval.value = option.interval;
  };
  select.addEventListener('change', synchronize);
  select.disabled = false;
  date.disabled = false;
  interval.disabled = false;
  select.dataset.ydwcBusyDisabled = '0';
  date.dataset.ydwcBusyDisabled = '0';
  interval.dataset.ydwcBusyDisabled = '0';
  operation.value = 'call';
  if (field) field.hidden = false;
  if (nonBlank(submit.dataset.ydwcCallLabel)) submit.textContent = submit.dataset.ydwcCallLabel;
  synchronize();
};

const renderResult = (root, state, message) => {
  root.dataset.state = state;
  const output = root.querySelector('[data-ydwc-merchant-result]');
  if (!output) return null;
  output.hidden = false;
  output.classList.remove('notice-info', 'notice-success', 'notice-warning', 'notice-error');
  output.classList.add(state === 'pending' ? 'notice-info' : (
    state === 'complete' ? 'notice-success' : (
      ['recoverable', 'manual-action'].includes(state) ? 'notice-warning' : 'notice-error'
    )
  ));
  const messageNode = output.querySelector('[data-ydwc-merchant-message]');
  if (messageNode) messageNode.textContent = message;
  return output;
};

const focusResult = (root) => root.querySelector('[data-ydwc-merchant-result]')?.focus();

const syncCreation = (root) => {
  const button = root?.querySelector('[data-ydwc-shipment-action="create"]');
  if (!button || root.getAttribute('aria-busy') === 'true' || root.dataset.ydwcRefreshRequired === '1') return;
  const blocked = root.dataset.ydwcRequoteRequired === '1' || root.querySelector('[data-ydwc-unsaved="1"]')
    || root.closest('[data-ydwc-quote-pending="1"]');
  if (blocked && !button.disabled) {
    button.dataset.ydwcPaused = '1';
    button.disabled = true;
  } else if (!blocked && button.dataset.ydwcPaused === '1') {
    delete button.dataset.ydwcPaused;
    button.disabled = false;
  }
};

const setBusy = (root, busy) => {
  root.setAttribute('aria-busy', busy ? 'true' : 'false');
  root.querySelectorAll('button, input, select, textarea').forEach((control) => {
    if (busy) {
      control.dataset.ydwcBusyDisabled = control.disabled ? '1' : '0';
      control.disabled = true;
      return;
    }
    if (Object.prototype.hasOwnProperty.call(control.dataset, 'ydwcBusyDisabled')) {
      control.disabled = control.dataset.ydwcBusyDisabled === '1';
      delete control.dataset.ydwcBusyDisabled;
    }
  });
  if (!busy) {
    syncCreation(root);
    const requote = root.querySelector('[data-ydwc-requote]');
    if (requote) {
      requote.disabled = Boolean(root.closest('[data-ydwc-order-workspace]')?.querySelector('[data-ydwc-unsaved="1"]'));
    }
  }
};

const applyAvailability = (root, availability) => {
  if (!availability || typeof availability !== 'object' || Array.isArray(availability)) return;
  root.querySelectorAll('[data-ydwc-shipment-action]').forEach((button) => {
    const operation = button.dataset.ydwcShipmentAction;
    if (typeof availability[operation] === 'boolean') button.hidden = !availability[operation];
  });
};

const packingValues = (container) => JSON.stringify(
  [...container.querySelectorAll('[data-ydwc-place-field], [data-ydwc-allocation-field]')].map((field) => field.value),
);

const notifyPackingChanged = (container, dirty) => {
  container.dataset.ydwcUnsaved = dirty ? '1' : '0';
  container.dispatchEvent(new CustomEvent('ydwc:packing-changed', { bubbles: true }));
  syncCreation(container.closest('[data-ydwc-merchant-panel]'));
};

const markShipmentRefreshRequired = (root) => {
  root.dataset.ydwcRefreshRequired = '1';
  root.querySelector('[data-ydwc-requote]')?.remove();
  const state = root.querySelector('[data-ydwc-current-state]');
  const nextStep = root.querySelector('[data-ydwc-next-step]');
  if (state) state.textContent = merchantShipmentPendingRefreshState();
  if (nextStep) nextStep.textContent = merchantShipmentPendingRefreshStep();
  root.querySelectorAll('[data-ydwc-shipment-action]').forEach((button) => {
    button.hidden = true;
    button.disabled = true;
    if (Object.prototype.hasOwnProperty.call(button.dataset, 'ydwcBusyDisabled')) {
      button.dataset.ydwcBusyDisabled = '1';
    }
  });
};

const offerRecalculation = (root, required = true) => {
  const pickup = root.closest('[data-ydwc-order-workspace]')?.querySelector('[data-ydwc-order-pickup][data-selected="1"]');
  const message = root.querySelector('[data-ydwc-merchant-result] [data-ydwc-merchant-message]');
  if (!pickup || !message) return;
  root.dataset.ydwcRequoteRequired = required ? '1' : '0';
  if (root.querySelector('[data-ydwc-requote]')) return;
  const button = root.ownerDocument.createElement('button');
  button.type = 'button';
  button.className = 'button';
  button.dataset.ydwcRequote = '1';
  button.disabled = Boolean(pickup.closest('[data-ydwc-order-workspace]').querySelector('[data-ydwc-unsaved="1"]'));
  button.textContent = __('Recalculate delivery', 'yandex-delivery-for-woocommerce');
  button.addEventListener('click', () => pickup.dispatchEvent(new CustomEvent('ydwc:recalculate', { detail: button })));
  // Other actions replace the status text. Keep the required next step available.
  message.after(button);
};

const renderFailure = (root, error) => {
  const code = error instanceof MerchantRequestError ? error.code : 'merchant_request_failed';
  if (error instanceof MerchantRequestError) applyAvailability(root, error.availability);
  if (code === 'package_drift') {
    renderResult(root, 'recoverable', merchantFailureMessage(code));
    offerRecalculation(root);
    return;
  }
  if (code === 'manual_action_required') {
    renderResult(root, 'manual-action', merchantFailureMessage(code));
    return;
  }
  if (code === 'document_failed') {
    renderResult(root, 'manual-action', merchantFailureMessage(code));
    return;
  }
  if (['claim_conflict', 'persistence_failure', 'provider_failure', 'document_request_failed', 'document_wait_timeout'].includes(code)) {
    renderResult(root, 'recoverable', merchantFailureMessage(code));
    return;
  }
  renderResult(root, 'error', merchantFailureMessage(code));
};

const renderDocumentActions = (container, response, config) => {
  if (!nonBlank(response.job_id)) return;
  const previous = container.parentElement?.querySelector('[data-ydwc-document-actions]');
  if (previous) previous.remove();
  const actions = container.ownerDocument.createElement('div');
  actions.dataset.ydwcDocumentActions = '1';
  ['download', 'print'].forEach((operation) => {
    const button = container.ownerDocument.createElement('button');
    button.type = 'button';
    button.className = 'button';
    button.textContent = operation === 'download' ? merchantDocumentDownloadLabel() : merchantDocumentPrintLabel();
    button.addEventListener('click', () => {
      const fetchForm = container.ownerDocument.createElement('form');
      fetchForm.method = 'post';
      fetchForm.action = config.ajaxUrl.href;
      fetchForm.target = '_blank';
      [['action', 'yandex_delivery_document_fetch'], ['nonce', config.actionNonces.document], ['job_id', response.job_id], ['operation', operation]].forEach(([name, value]) => {
        const input = container.ownerDocument.createElement('input');
        input.type = 'hidden';
        input.name = name;
        input.value = value;
        fetchForm.append(input);
      });
      container.ownerDocument.body.append(fetchForm);
      fetchForm.submit();
      fetchForm.remove();
    });
    actions.append(button);
  });
  container.insertAdjacentElement('afterend', actions);
};

const prepareDocument = async (root, config, payload, fetchImpl, lifetimeSignal) => {
  const controller = new AbortController();
  const cancel = () => controller.abort();
  lifetimeSignal.addEventListener('abort', cancel, { once: true });
  const timeout = setTimeout(cancel, 60000);
  const assertActive = () => {
    if (controller.signal.aborted || !root.isConnected) throw new MerchantRequestError('document_wait_timeout');
  };
  try {
    let response = await ajax(config, 'document', payload, fetchImpl, controller.signal);
    assertActive();
    while (response.status === 'queued') {
      renderResult(root, 'pending', merchantOperationMessage('document', 'queued'));
      await new Promise((resolve, reject) => {
        const abort = () => {
          clearTimeout(timer);
          reject(new MerchantRequestError('document_wait_timeout'));
        };
        const timer = setTimeout(() => {
          controller.signal.removeEventListener('abort', abort);
          resolve();
        }, 1000);
        controller.signal.addEventListener('abort', abort, { once: true });
      });
      assertActive();
      response = await ajax(config, 'document', {
        operation: 'status',
        document_operation: payload.operation,
        shipment_key: payload.shipment_key,
      }, fetchImpl, controller.signal);
      assertActive();
    }
    if (response.status !== 'completed' || !nonBlank(response.job_id)) {
      throw new MerchantRequestError('document_failed');
    }
    return response;
  } catch (error) {
    if (controller.signal.aborted) throw new MerchantRequestError('document_wait_timeout');
    throw error;
  } finally {
    clearTimeout(timeout);
    lifetimeSignal.removeEventListener('abort', cancel);
  }
};

const bindShipmentActions = (root, config, fetchImpl, confirmImpl) => {
  root.querySelectorAll('[data-ydwc-shipment-action]').forEach((button) => {
    button.addEventListener('click', async () => {
      const operation = button.dataset.ydwcShipmentAction;
      if (!['create', 'retry', 'cancel', 'refresh', 'continue'].includes(operation) || button.disabled) return;
      const confirmation = button.dataset.ydwcConfirm;
      if (nonBlank(confirmation) && !confirmImpl(confirmation)) return;
      setBusy(root, true);
      renderResult(root, 'pending', merchantPendingMessage());
      let accepted = false;
      try {
        const response = await ajax(config, operation, {
          shipment_key: root.dataset.shipmentKey,
          order_id: root.dataset.orderId,
          version: button.dataset.ydwcVersion,
        }, fetchImpl);
        if (operation === 'continue') {
          if (response.reload === true) {
            root.ownerDocument.defaultView.location.reload();
            return;
          }
          if (Number.isSafeInteger(response.version)) button.dataset.ydwcVersion = String(response.version);
          renderResult(root, 'recoverable', merchantShipmentContinuationMessage(response.error_code));
          accepted = true;
          return;
        }
        applyAvailability(root, response.availability);
        markShipmentRefreshRequired(root);
        renderResult(root, 'complete', merchantShipmentUpdatedMessage());
        root.dispatchEvent(new CustomEvent('ydwc:shipment-updated', { bubbles: true }));
        accepted = true;
      } catch (error) {
        renderFailure(root, error);
      } finally {
        setBusy(root, false);
        if (accepted) focusResult(root);
        else if (button.isConnected) button.focus();
      }
    });
  });
};

const bindOperations = (root, config, fetchImpl, confirmImpl, lifetimeSignal) => {
  root.querySelectorAll('[data-ydwc-merchant-operation]').forEach((container) => {
    const operation = container.dataset.ydwcMerchantOperation;
    let savedPacking;
    if (operation === 'places') {
      savedPacking = packingValues(container);
      const onPackingEdit = () => {
        const dirty = savedPacking !== packingValues(container);
        if (dirty || container.dataset.ydwcUnsaved === '1') notifyPackingChanged(container, dirty);
      };
      ['input', 'change', 'click', 'drop', 'keydown'].forEach((type) => {
        container.addEventListener(type, onPackingEdit, { signal: lifetimeSignal });
      });
    }
    const execute = async (event) => {
      event.preventDefault();
      if (lifetimeSignal.aborted || root.getAttribute('aria-busy') === 'true') return;
      if (!['warehouse', 'courier', 'document', 'places'].includes(operation)) return;
      const submit = container.querySelector('[data-ydwc-submit], [type="submit"]');
      const confirmation = submit?.dataset.ydwcConfirm;
      if (nonBlank(confirmation) && !confirmImpl(confirmation)) return;
      let payload;
      try {
        payload = operationPayload(container);
        const submitter = event.submitter || event.currentTarget;
        if (operation === 'document' && nonBlank(submitter?.dataset?.ydwcDocumentOperation)) {
          payload.operation = submitter.dataset.ydwcDocumentOperation;
        }
        if (operation === 'places') payload.places = placePlanPayload(container);
      } catch (error) {
        renderFailure(root, error);
        return;
      }
      if (operation === 'places') notifyPackingChanged(container, true);
      setBusy(root, true);
      renderResult(root, 'pending', merchantPendingMessage());
      let accepted = false;
      try {
        if (operation === 'document') container.parentElement?.querySelector('[data-ydwc-document-actions]')?.remove();
        const response = operation === 'document'
          ? await prepareDocument(root, config, payload, fetchImpl, lifetimeSignal)
          : await ajax(config, operation, payload, fetchImpl);
        if (lifetimeSignal.aborted || !root.isConnected) return;
        if (operation === 'courier' && response.status === 'options') {
          applyCourierOptions(container, response);
        }
        renderResult(
          root,
          merchantOperationState(operation, response.status),
          merchantOperationMessage(operation, response.status, payload.operation),
        );
        if (operation === 'places' && payload.operation === 'save') {
          savedPacking = packingValues(container);
          notifyPackingChanged(container, false);
          offerRecalculation(root, response.requires_requote === true);
        }
        if (operation === 'document' && response.status === 'completed') {
          renderDocumentActions(container, response, config);
        }
        if (operation === 'courier' && response.status !== 'options') {
          root.dataset.ydwcRefreshRequired = '1';
          root.querySelectorAll('[data-ydwc-merchant-operation="courier"] [data-ydwc-submit]').forEach((button) => {
            button.hidden = true;
            button.disabled = true;
            if (Object.prototype.hasOwnProperty.call(button.dataset, 'ydwcBusyDisabled')) {
              button.dataset.ydwcBusyDisabled = '1';
            }
          });
        }
        if (operation === 'warehouse') {
          root.querySelectorAll('[data-ydwc-merchant-operation="warehouse"] [data-ydwc-submit]').forEach((button) => {
            button.hidden = true;
            button.disabled = true;
            if (Object.prototype.hasOwnProperty.call(button.dataset, 'ydwcBusyDisabled')) {
              button.dataset.ydwcBusyDisabled = '1';
            }
          });
        }
        accepted = true;
      } catch (error) {
        if (!lifetimeSignal.aborted && root.isConnected) {
          if (operation === 'places') notifyPackingChanged(container, savedPacking !== packingValues(container));
          renderFailure(root, error);
        }
      } finally {
        setBusy(root, false);
        if (!lifetimeSignal.aborted && root.isConnected) {
          if (accepted && ['warehouse', 'document'].includes(operation)) focusResult(root);
          else if (submit?.isConnected) submit.focus();
        }
      }
    };
    if (container.tagName === 'FORM') container.addEventListener('submit', execute);
    else container.querySelectorAll('[data-ydwc-submit]').forEach((button) => button.addEventListener('click', execute));
  });
};

const mountDropoff = (root, config, fetchImpl, storage) => {
  const stationId = root.dataset.stationId;
  const handoff = root.closest('[data-ydwc-handoff]');
  const mode = handoff?.querySelector('[name="handoff_mode"]');
  const pointInput = handoff?.querySelector('[name="point_id"]');
  const courierSettings = handoff?.querySelectorAll('[data-ydwc-courier-settings]');
  const pointSummary = handoff?.querySelector('[data-ydwc-handoff-point-summary]');
  if (!pointInput && !nonBlank(stationId)) return null;
  const updateMode = () => {
    const dropoff = mode.value === 'dropoff';
    root.hidden = !dropoff;
    for (const section of courierSettings) section.hidden = dropoff;
    if (pointSummary) pointSummary.hidden = !dropoff;
    handoff.querySelector('[form="ydwc-handoff-form"]').disabled = dropoff && !pointInput.value;
  };
  if (mode) {
    mode.addEventListener('change', updateMode);
    updateMode();
  }
  const labels = merchantDropoffLabels();
  const dropoffStorage = createMerchantDropoffStorage(storage);
  let destroyed = false;
  const assigned = nonBlank(root.dataset.dropoffPointId);
  const readiness = root.closest('td')?.querySelector('[data-ydwc-dropoff-readiness]') || null;
  const selected = root.ownerDocument.createElement('div');
  selected.className = 'ydwc-merchant-dropoff-selected';
  selected.hidden = true;
  selected.setAttribute('role', 'status');
  selected.setAttribute('aria-live', 'polite');
  selected.setAttribute('aria-atomic', 'true');
  const selectedLabel = root.ownerDocument.createElement('span');
  selectedLabel.className = 'ydwc-merchant-dropoff-selected__label';
  selectedLabel.textContent = labels.selected;
  const selectedName = root.ownerDocument.createElement('strong');
  selectedName.className = 'ydwc-merchant-dropoff-selected__name';
  const selectedAddress = root.ownerDocument.createElement('span');
  selectedAddress.className = 'ydwc-merchant-dropoff-selected__address';
  selected.append(selectedLabel, selectedName, selectedAddress);
  (pointSummary || root).append(selected);
  const picker = createMerchantDropoffWidget({
    routes: config.dropoffRoutes,
    stationId,
    selectionSink: pointInput ? (point) => {
      pointInput.value = point?.id || '';
      updateMode();
    } : undefined,
    storage,
    request: (route, payload) => rest(config, route, payload, fetchImpl),
    viewFactory: createBrowserPointPickerView({
      labels: { ...labels, choose: assigned ? labels.change : labels.choose },
      // Drop-off eligibility is mandatory and enforced by the server, not a display toggle.
      filtersEnabled: false,
      packageLabel: root.dataset.warehouseName || '',
      dialogMode: true,
      searchScope: 'catalog',
      catalogControls: createDropoffCityControl({
        findCities: async (location) => (await rest(
          config, config.dropoffRoutes.cities, { location }, fetchImpl,
        )).variants,
      }),
      matchesSearch: (address, query) => query.split(/[\s,]+/u).every((part) => address.includes(part)),
      listPageSize: 50,
      resetEnabled: false,
      changeTriggerOnSelection: true,
    }),
  });
  picker.mount(root);
  const unsubscribe = picker.subscribe((state) => {
    const pointId = state.selectedPointId;
    const point = state.selectedPoint;
    const address = point?.full_address || '';
    const name = point?.name !== pointId ? point?.name || '' : '';
    selected.hidden = !pointId || !nonBlank(address);
    selectedName.textContent = name || address;
    selectedAddress.textContent = name ? address : '';
    selectedAddress.hidden = !nonBlank(name);
    if (readiness) {
      readiness.dataset.ydwcDropoffReadiness = pointId ? 'validation_required' : 'unassigned';
      readiness.textContent = pointId ? labels.assigned : labels.unassigned;
    }
  });
  const pointId = assigned ? root.dataset.dropoffPointId : null;
  const restoredPoint = pointId && stationId
    ? dropoffStorage.loadPoint(stationId, pointId)
    : null;
  picker.restoreSelection(pointId, restoredPoint);
  if (pointId && !restoredPoint) {
    rest(config, config.dropoffRoutes.resolve, { pickup_point_id: pointId }, fetchImpl)
      .then((response) => {
        if (destroyed || picker.getState().selectedPointId !== pointId) return;
        picker.restoreSelection(pointId, merchantDropoffPoint(response.point));
        if (stationId) {
          dropoffStorage.save(
            { station_id: stationId, dropoff_point_id: pointId },
            picker.getState().selectedPoint,
          );
        }
      })
      .catch(() => {});
  }
  return Object.freeze({
    destroy() {
      destroyed = true;
      mode?.removeEventListener('change', updateMode);
      unsubscribe();
      picker.destroy();
      selected.remove();
    },
  });
};

const mounted = new WeakMap();

export const mountMerchant = (rawConfig = window.YandexDeliveryMerchant, {
  documentRef = document,
  fetchImpl = window.fetch,
  storage = window.localStorage,
  locationRef = window.location,
  confirmImpl = window.confirm.bind(window),
} = {}) => {
  const config = validateConfig(rawConfig, locationRef);
  if (typeof confirmImpl !== 'function') {
    throw new TypeError('Merchant confirmation handler is invalid.');
  }
  if (mounted.has(documentRef)) return mounted.get(documentRef);
  const pickers = [];
  const placeEditors = [];
  const documentLifetime = new AbortController();
  bindTrackingCopy(documentRef, documentLifetime.signal);
  documentRef.querySelectorAll('[data-ydwc-place-editor]').forEach((editor) => {
    placeEditors.push(bindPlaceEditor(editor));
  });
  documentRef.querySelectorAll('[data-ydwc-merchant-panel]').forEach((root) => {
    bindPickupWarehouseSelection(root);
    bindShipmentActions(root, config, fetchImpl, confirmImpl);
    bindOperations(root, config, fetchImpl, confirmImpl, documentLifetime.signal);
  });
  documentRef.querySelectorAll('[data-ydwc-order-pickup]').forEach((root) => {
    const workspace = root.closest('[data-ydwc-order-workspace]');
    pickers.push(mountOrderPickup(root, {
      setQuotePending: (pending) => {
        if (!workspace) return;
        workspace.dataset.ydwcQuotePending = pending ? '1' : '0';
        workspace.querySelectorAll('[data-ydwc-merchant-panel]').forEach(syncCreation);
      },
      findCities: async (location) => (await rest(config, config.dropoffRoutes.cities, { location }, fetchImpl)).variants,
      request: (data) => ajax(config, 'order_pickup', {
        order_id: root.dataset.ydwcOrderPickup, ...data,
      }, fetchImpl, documentLifetime.signal),
      reload: () => locationRef.reload(),
      signal: documentLifetime.signal,
    }));
  });
  documentRef.querySelectorAll('[data-ydwc-merchant-dropoff]').forEach((root) => {
    const picker = mountDropoff(root, config, fetchImpl, storage);
    if (picker) pickers.push(picker);
  });
  const api = Object.freeze({
    unmount: () => {
      documentLifetime.abort();
      placeEditors.splice(0).forEach((editor) => editor.destroy());
      pickers.splice(0).forEach((picker) => picker.destroy());
    },
  });
  mounted.set(documentRef, api);
  return api;
};

if (typeof window !== 'undefined' && window.YandexDeliveryMerchant) {
  const boot = () => {
    try { mountMerchant(); }
    catch (_) {
      document.documentElement.dataset.ydwcMerchantError = merchantBootErrorCode();
    }
  };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot, { once: true });
  else boot();
}
