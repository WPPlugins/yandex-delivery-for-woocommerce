import { __ } from '../../../../../assets/src/i18n.js';

const REST_NONCE_FIELDS = /^(?:rest[-_]?nonce|wp[-_]?rest(?:[-_]?nonce)?|wp[-_]?nonce|x[-_]?wp[-_]?nonce)$/i;
const SENSITIVE_FIELD = /(?:^|[_-])(?:nonce|token|secret|credentials?|password|authorization|api[-_]?key|access[-_]?key|private[-_]?key)s?(?:$|[_-])/i;

const exactOriginUrl = (value, label, location = window.location) => {
  if (typeof value !== 'string' || value.trim() === '') throw new TypeError(`${label} is required.`);
  let parsed;
  try {
    parsed = new URL(value, location.href);
  } catch (_) {
    throw new TypeError(`${label} is invalid.`);
  }
  if (
    parsed.origin !== location.origin ||
    (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') ||
    parsed.username !== '' ||
    parsed.password !== ''
  ) {
    throw new TypeError(`${label} must have the current origin.`);
  }
  return parsed;
};

const routeUrl = (restRoot, route, location = window.location) => {
  const root = exactOriginUrl(restRoot, 'restRoot', location);
  if (root.searchParams.has('rest_route')) {
    const path = root.searchParams.get('rest_route');
    const base = new URL(path.endsWith('/') ? path : `${path}/`, root.origin);
    const resolved = new URL(route, base);
    if (resolved.origin !== root.origin || !resolved.href.startsWith(base.href)) {
      throw new TypeError('Warehouse route must remain below restRoot.');
    }
    root.searchParams.set('rest_route', resolved.pathname);
    return root;
  }
  const base = new URL(root.href.endsWith('/') ? root.href : `${root.href}/`);
  const resolved = new URL(route, base);
  if (resolved.origin !== location.origin || !resolved.href.startsWith(base.href)) {
    throw new TypeError('Warehouse route must remain below restRoot.');
  }
  return resolved;
};

const isReservedNonceField = (key) => (
  typeof key === 'string' && (
    key === 'nonce' ||
    key === 'onboarding_nonce' ||
    REST_NONCE_FIELDS.test(key) ||
    SENSITIVE_FIELD.test(key.replace(/([a-z])([A-Z])/g, '$1_$2'))
  )
);

const cleanPayload = (payload, allowSensitive = () => false, path = []) => {
  if (Array.isArray(payload)) return payload.map((value, index) => cleanPayload(value, allowSensitive, [...path, index]));
  if (!payload || typeof payload !== 'object') return payload;
  return Object.keys(payload).reduce((clean, key) => {
    if (!isReservedNonceField(key) || allowSensitive(key, path)) clean[key] = cleanPayload(payload[key], allowSensitive, [...path, key]);
    return clean;
  }, {});
};

const validConfig = (config, location = window.location) => {
  if (!config || typeof config !== 'object' || !config.actionNonces || typeof config.actionNonces !== 'object') {
    throw new TypeError('Warehouse configuration is invalid.');
  }
  const actions = ['connection', 'onboarding', 'warehouse', 'warehouseRegistry', 'runtimeSettings'];
  const values = actions.map((name) => config.actionNonces[name]);
  if (
    typeof config.restNonce !== 'string' || config.restNonce === '' ||
    Object.keys(config.actionNonces).length !== actions.length ||
    values.some((value) => typeof value !== 'string' || value === '') ||
    new Set(values).size !== values.length || values.includes(config.restNonce)
  ) {
    throw new TypeError('Warehouse nonces must be distinct.');
  }
  return Object.freeze({
    restRoot: exactOriginUrl(config.restRoot, 'restRoot', location),
    warehouseModuleUrl: exactOriginUrl(config.warehouseModuleUrl, 'warehouseModuleUrl', location),
    ajaxUrl: optionalAjaxUrl(config, location),
    restNonce: config.restNonce,
    actionNonces: Object.freeze({ ...config.actionNonces }),
  });
};

const optionalAjaxUrl = (config, location) => {
  const configured = typeof config.ajaxUrl === 'string'
    ? config.ajaxUrl
    : (typeof window !== 'undefined' && typeof window.ajaxurl === 'string' ? window.ajaxurl : null);
  return configured === null ? null : exactOriginUrl(configured, 'ajaxUrl', location);
};

const responseBody = async (response) => {
  if (!response || !response.ok) throw new TypeError('Warehouse request was rejected.');
  return response.json();
};

const responseObject = async (response, label) => {
  const body = await responseBody(response);
  if (!body || typeof body !== 'object' || Array.isArray(body)) throw new TypeError(`${label} response is invalid.`);
  return body;
};

const safeAjaxPayload = (payload) => {
  const clean = cleanPayload(payload);
  if (!clean || typeof clean !== 'object' || Array.isArray(clean)) throw new TypeError('Admin request payload is invalid.');
  return clean;
};

/* The connection action alone accepts this rendered password field. Its value
 * cannot enter any nested object or another action, and all other secret-like
 * keys still follow the recursive transport scrubber. */
const safeConnectionPayload = (payload) => {
  const clean = cleanPayload(payload, (key, path) => path.length === 0 && key === 'ydwc_delivery_token');
  if (!clean || typeof clean !== 'object' || Array.isArray(clean)) throw new TypeError('Admin request payload is invalid.');
  return clean;
};

const ajaxMutation = async (config, nonceName, action, payload = {}, { fetchImpl = window.fetch, location = window.location } = {}, payloadCleaner = safeAjaxPayload) => {
  const safe = validConfig(config, location);
  if (!safe.ajaxUrl || typeof fetchImpl !== 'function' || typeof action !== 'string' || action === '') {
    throw new TypeError('Admin action transport is unavailable.');
  }
  const body = new URLSearchParams();
  Object.entries(payloadCleaner(payload)).forEach(([key, value]) => {
    if (typeof value === 'string' || typeof value === 'number' || typeof value === 'boolean') body.set(key, String(value));
  });
  body.set('action', action);
  body.set('nonce', safe.actionNonces[nonceName]);
  return responseObject(await fetchImpl(safe.ajaxUrl.href, {
    method: 'POST', credentials: 'same-origin',
    headers: { Accept: 'application/json', 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8', 'X-WP-Nonce': safe.restNonce },
    body: body.toString(),
  }), 'Admin action');
};

export const normalizeConnectionResult = (payload) => {
  if (!payload || typeof payload !== 'object' || Array.isArray(payload) || payload.ok !== true || !Number.isSafeInteger(payload.warehouse_count) || payload.warehouse_count < 0 || !Array.isArray(payload.warehouses)) {
    throw new TypeError('Connection response is invalid.');
  }
  const warehouses = payload.warehouses.map((warehouse) => {
    if (!warehouse || typeof warehouse !== 'object' || Array.isArray(warehouse) || typeof warehouse.station_id !== 'string' || warehouse.station_id.trim() === '' || warehouse.station_id.length > 191 || typeof warehouse.name !== 'string' || warehouse.name.trim() === '' || warehouse.name.length > 255) {
      throw new TypeError('Connection response is invalid.');
    }
    return Object.freeze({ station_id: warehouse.station_id, name: warehouse.name });
  });
  if (warehouses.length !== payload.warehouse_count) throw new TypeError('Connection response is invalid.');
  return Object.freeze({
    ok: true, warehouse_count: warehouses.length, warehouses: Object.freeze(warehouses),
    ...(payload.readiness && { readiness: payload.readiness }),
  });
};

export const connectionCheck = async (config, payload, options = {}) => normalizeConnectionResult(
  await ajaxMutation(config, 'connection', 'yandex_delivery_connection_check', payload, options, safeConnectionPayload),
);

const RUNTIME_SECTIONS = Object.freeze({
  automation: Object.freeze(['create_trigger', 'payment_gateways', 'delivered_status', 'returned_status', 'cancelled_status']),
  catalog: Object.freeze(['fallback_enabled', 'weight', 'length', 'width', 'height', 'weight_unit', 'dimension_unit']),
  'item-services': Object.freeze(['fitting_allowed', 'partial_refusal_allowed']),
  technical: Object.freeze([
    'regular_interval_seconds', 'retry_base_delay_seconds', 'max_retries',
    'document_max_attempts', 'document_retry_delay_seconds',
  ]),
  retention: Object.freeze(['pdf_retention_days', 'privacy_evidence_retention_days']),
});

export const runtimeSettingsSave = async (config, section, payload, options = {}) => {
  const expected = RUNTIME_SECTIONS[section];
  if (!expected || !payload || typeof payload !== 'object' || Array.isArray(payload)) {
    throw new TypeError('Runtime settings payload is invalid.');
  }
  const keys = Object.keys(payload).sort();
  if (
    keys.length !== expected.length ||
    !keys.every((key, index) => key === [...expected].sort()[index]) ||
    expected.some((key) => key !== 'payment_gateways' && typeof payload[key] !== 'string') ||
    (section === 'automation' && (!Array.isArray(payload.payment_gateways) || payload.payment_gateways.some((id) => typeof id !== 'string')))
  ) {
    throw new TypeError('Runtime settings payload is invalid.');
  }
  const transportPayload = section === 'automation'
    ? { ...payload, payment_gateways: JSON.stringify(payload.payment_gateways) }
    : payload;
  const result = await ajaxMutation(
    config,
    'runtimeSettings',
    'yandex_delivery_runtime_settings_save',
    { section, ...transportPayload },
    options,
  );
  if (
    !result || typeof result !== 'object' || Array.isArray(result) ||
    result.ok !== true || result.section !== section || Object.keys(result).length !== 2
  ) {
    throw new TypeError('Runtime settings response is invalid.');
  }
  return Object.freeze({ ok: true, section });
};
/**
 * Sends exactly the two business nonces needed by a warehouse mutation.  A
 * wp_rest nonce is transport-only and is therefore sent exclusively as a
 * header; user input cannot override either trust domain.
 */
export const warehouseMutation = async (config, operation, payload = {}, { fetchImpl = window.fetch, location = window.location } = {}) => {
  const safe = validConfig(config, location);
  if (!['create', 'import', 'reconcile', 'retry'].includes(operation) || typeof fetchImpl !== 'function') {
    throw new TypeError('Warehouse mutation is invalid.');
  }
  const body = {
    ...(cleanPayload(payload) || {}),
    nonce: safe.actionNonces.warehouse,
    onboarding_nonce: safe.actionNonces.onboarding,
  };
  const response = await fetchImpl(routeUrl(safe.restRoot.href, `warehouse/${operation}`, location).href, {
    method: 'POST',
    credentials: 'same-origin',
    headers: {
      Accept: 'application/json',
      'Content-Type': 'application/json',
      'X-WP-Nonce': safe.restNonce,
    },
    body: JSON.stringify(body),
  });
  return responseBody(response);
};

export const warehouseDefault = async (config, stationId, options = {}) => {
  if (typeof stationId !== 'string' || stationId.trim() === '' || stationId.length > 191) {
    throw new TypeError('A warehouse station ID is required.');
  }
  const result = await ajaxMutation(
    config,
    'warehouseRegistry',
    'yandex_delivery_warehouse_default',
    { station_id: stationId },
    options,
  );
  if (
    !result || typeof result !== 'object' || Array.isArray(result) ||
    result.ok !== true || result.station_id !== stationId || Object.keys(result).length !== 2
  ) {
    throw new TypeError('Warehouse default response is invalid.');
  }
  return Object.freeze({ ok: true, station_id: stationId });
};

export const warehouseStatus = async (config, { fetchImpl = window.fetch, location = window.location } = {}) => {
  const safe = validConfig(config, location);
  if (typeof fetchImpl !== 'function') throw new TypeError('Warehouse status transport is unavailable.');
  const response = await fetchImpl(routeUrl(safe.restRoot.href, 'warehouse/status', location).href, {
    method: 'GET', credentials: 'same-origin', headers: { Accept: 'application/json', 'X-WP-Nonce': safe.restNonce },
  });
  return responseBody(response);
};

/** Validate both remotely loaded values before importing or making a request. */
const warehouseMounts = new WeakMap();

const mountWarehouseSetupOnce = async (config, { root, fetchImpl, location, importImpl }) => {
  const safe = validConfig(config, location);
  if (!root || typeof importImpl !== 'function') return null;
  const component = await importImpl(safe.warehouseModuleUrl.href);
  if (!component || typeof component.mountWarehouseSetup !== 'function') throw new TypeError('Warehouse module is invalid.');
  const initialState = await warehouseStatus(config, { fetchImpl, location });
  const actions = Object.freeze({
    create: (payload) => warehouseMutation(config, 'create', payload, { fetchImpl, location }),
    import: (payload) => warehouseMutation(config, 'import', payload, { fetchImpl, location }),
    reconcile: (payload) => warehouseMutation(config, 'reconcile', payload, { fetchImpl, location }),
    retry: (payload) => warehouseMutation(config, 'retry', payload, { fetchImpl, location }),
  });
  return component.mountWarehouseSetup({ root, initialState, actions });
};

/** Repeated adapter mounting reuses the first in-flight or mounted component. */
export const mountWarehouseSetup = (config, { root = document.querySelector('[data-ydwc-warehouse-setup]'), fetchImpl = window.fetch, location = window.location, importImpl = (url) => import(url) } = {}) => {
  // Validate every invocation before consulting an existing mount. A later
  // malformed configuration must not be silently accepted because a root was
  // previously mounted with valid values.
  try {
    validConfig(config, location);
  } catch (error) {
    return Promise.reject(error);
  }
  if (!root || (typeof root !== 'object' && typeof root !== 'function')) return Promise.resolve(null);
  const existing = warehouseMounts.get(root);
  if (existing) return existing;
  let mounting;
  mounting = mountWarehouseSetupOnce(config, { root, fetchImpl, location, importImpl }).then((mounted) => {
    if (!mounted || typeof mounted !== 'object' || typeof mounted.unmount !== 'function') return mounted;
    return Object.freeze({
      ...mounted,
      unmount: () => {
        mounted.unmount();
        if (warehouseMounts.get(root) === mounting) warehouseMounts.delete(root);
      },
    });
  });
  warehouseMounts.set(root, mounting);
  mounting.catch(() => { if (warehouseMounts.get(root) === mounting) warehouseMounts.delete(root); });
  return mounting;
};

const boundDocuments = new WeakMap();
const formPayload = (element) => {
  if (typeof FormData === 'undefined') return {};
  const entries = {};
  try {
    new FormData(element && element.form ? element.form : element).forEach((value, key) => {
      if (typeof value !== 'string') return;
      if (Object.prototype.hasOwnProperty.call(entries, key)) {
        entries[key] = Array.isArray(entries[key]) ? [...entries[key], value] : [entries[key], value];
      } else entries[key] = value;
    });
  } catch (_) {
    return {};
  }
  return entries;
};

const safeResultText = (result) => (
  result && result.ok === true
    ? __('Saved.', 'yandex-delivery-for-woocommerce')
    : __('Request could not be completed.', 'yandex-delivery-for-woocommerce')
);

const setText = (documentRef, selector, text) => {
  const output = documentRef.querySelector && documentRef.querySelector(selector);
  if (output) output.textContent = text;
};

const showWarehouseChoices = (documentRef, result) => {
  const form = documentRef.querySelector && documentRef.querySelector('form[data-ydwc-warehouse-choice]');
  const select = documentRef.querySelector && documentRef.querySelector('[data-ydwc-warehouse-select]');
  if (!form || !select || typeof documentRef.createElement !== 'function') return;
  select.replaceChildren();
  result.warehouses.forEach((warehouse) => {
    const option = documentRef.createElement('option');
    option.value = warehouse.station_id;
    option.textContent = warehouse.name;
    select.append(option);
  });
  form.hidden = result.warehouses.length === 0;
};

const refreshConnectionReadiness = (documentRef, readiness, location) => {
  if (!readiness) return;
  const notice = documentRef.querySelector('[data-ydwc-connection-status]');
  if (notice) {
    notice.querySelector('strong').textContent = readiness.connectionMessage;
    notice.classList.toggle('notice-success', readiness.items.connection.ready);
    notice.classList.toggle('notice-warning', !readiness.items.connection.ready);
  }
  const checklist = documentRef.querySelector('#ydwc-settings-readiness');
  if (!checklist) return;
  const actionUrl = exactOriginUrl(readiness.action.url, 'setup action', location);
  const rows = checklist.querySelectorAll('[data-ydwc-setup-step], [data-ydwc-readiness-item]');
  for (const row of rows) {
    const item = readiness.items[row.dataset.ydwcSetupStep || row.dataset.ydwcReadinessItem];
    row.dataset.state = item.ready ? 'ready' : 'needs-attention';
    row.querySelector('.ydwc-setup-step__state, .ydwc-readiness-item__state').textContent =
      item.ready ? readiness.readyLabel : readiness.attentionLabel;
    row.querySelector('p').textContent = item.message;
  }
  const overall = checklist.querySelector('[data-ydwc-overall-readiness]');
  overall.querySelector('strong').textContent = readiness.message;
  overall.classList.toggle('notice-success', readiness.ready);
  overall.classList.toggle('notice-warning', !readiness.ready);
  const action = checklist.querySelector('.ydwc-next-action');
  action.toggleAttribute('data-ydwc-next-action', !readiness.ready);
  action.toggleAttribute('data-ydwc-ready-action', readiness.ready);
  const link = action.querySelector('a');
  link.href = actionUrl.href;
  link.textContent = readiness.action.label;

  const warehouses = documentRef.querySelector('#ydwc-settings-warehouses');
  if (warehouses && !readiness.items.warehouse.ready) warehouses.open = true;
};

const bind = (documentRef, selector, eventName, listener, removers) => {
  if (!documentRef || typeof documentRef.querySelectorAll !== 'function') return;
  documentRef.querySelectorAll(selector).forEach((element) => {
    element.addEventListener(eventName, listener);
    removers.push(() => element.removeEventListener(eventName, listener));
  });
};

/**
 * Bind the reviewed admin controls exactly once per document. Results are
 * rendered as fixed UI text; no raw server response is inserted into the DOM.
 */
export const bindAdminActions = (config, { documentRef = document, fetchImpl = window.fetch, location = window.location, importImpl = (url) => import(url) } = {}) => {
  validConfig(config, location);
  if (!documentRef || (typeof documentRef !== 'object' && typeof documentRef !== 'function')) return Object.freeze({ unmount: () => undefined });
  const existing = boundDocuments.get(documentRef);
  if (existing) return existing;
  const removers = [];
  const invoke = (operation, outputSelector) => async (event) => {
    event.preventDefault();
    try {
      const result = await operation(formPayload(event.currentTarget), event.currentTarget);
      const output = documentRef.querySelector && documentRef.querySelector(outputSelector);
      if (output) output.textContent = safeResultText(result);
    } catch (_) {
      const output = documentRef.querySelector && documentRef.querySelector(outputSelector);
      if (output) output.textContent = __('Request could not be completed.', 'yandex-delivery-for-woocommerce');
    }
  };
  const connection = async (event) => {
    event.preventDefault();
    const payload = formPayload(event.currentTarget);
    let result;
    try {
      result = await connectionCheck(config, payload, { fetchImpl, location });
    } catch (_) {
      setText(
        documentRef,
        '[data-ydwc-connection-result]',
        __('Connection check failed. Existing credentials were kept.', 'yandex-delivery-for-woocommerce'),
      );
      return;
    }
    showWarehouseChoices(documentRef, result);
    setText(documentRef, '[data-ydwc-connection-result]', __('Connection verified.', 'yandex-delivery-for-woocommerce'));
    refreshConnectionReadiness(documentRef, result.readiness, location);
  };
  const warehouseChoice = invoke(async (payload) => {
    if (typeof payload.station_id !== 'string' || payload.station_id === '') {
      throw new TypeError('A warehouse selection is required.');
    }
    const result = await warehouseMutation(
      config,
      'import',
      { station_id: payload.station_id },
      { fetchImpl, location },
    );
    if (!result || result.phase !== 'configured') return { ok: false };
    return warehouseDefault(config, payload.station_id, { fetchImpl, location });
  }, '[data-ydwc-warehouse-choice-result]');
  bind(documentRef, 'form[data-ydwc-connection]', 'submit', connection, removers);
  bind(documentRef, 'form[data-ydwc-warehouse-choice]', 'submit', warehouseChoice, removers);
  bind(documentRef, 'form[data-ydwc-runtime-settings]', 'submit', async (event) => {
    event.preventDefault();
    const section = event.currentTarget && event.currentTarget.dataset
      ? event.currentTarget.dataset.ydwcRuntimeSettings
      : null;
    try {
      if (typeof section !== 'string') throw new TypeError('Runtime settings section is invalid.');
      const payload = formPayload(event.currentTarget);
      delete payload.action;
      delete payload.section;
      if (section === 'automation' && !Object.prototype.hasOwnProperty.call(payload, 'payment_gateways')) {
        payload.payment_gateways = [];
      } else if (section === 'automation' && typeof payload.payment_gateways === 'string') {
        payload.payment_gateways = [payload.payment_gateways];
      }
      const result = await runtimeSettingsSave(config, section, payload, { fetchImpl, location });
      setText(documentRef, `[data-ydwc-runtime-settings-result="${section}"]`, safeResultText(result));
    } catch (_) {
      if (typeof section === 'string' && Object.prototype.hasOwnProperty.call(RUNTIME_SECTIONS, section)) {
        setText(
          documentRef,
          `[data-ydwc-runtime-settings-result="${section}"]`,
          __('Request could not be completed.', 'yandex-delivery-for-woocommerce'),
        );
      }
    }
  }, removers);
  const root = documentRef.querySelector && documentRef.querySelector('[data-ydwc-warehouse-setup]');
  if (root) mountWarehouseSetup(config, { root, fetchImpl, location, importImpl }).catch(() => {
    root.textContent = __('Pickup location form could not be loaded. Reload the page and try again.', 'yandex-delivery-for-woocommerce');
  });
  const binding = Object.freeze({ unmount: () => {
    removers.splice(0).forEach((remove) => remove());
    if (boundDocuments.get(documentRef) === binding) boundDocuments.delete(documentRef);
  } });
  boundDocuments.set(documentRef, binding);
  return binding;
};

if (typeof window !== 'undefined' && window.YandexDeliveryAdmin) {
  bindAdminActions(window.YandexDeliveryAdmin);
}
