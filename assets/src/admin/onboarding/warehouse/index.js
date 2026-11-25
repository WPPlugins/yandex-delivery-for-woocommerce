import { __, sprintf } from '../../../i18n.js';

const SCHEMA_VERSION = 1;

const PHASE_ACTIONS = Object.freeze({
  idle: Object.freeze(['create', 'import']),
  error: Object.freeze(['create', 'import']),
  pending: Object.freeze([]),
  unknown: Object.freeze(['reconcile']),
  retry_ready: Object.freeze(['retry']),
  configured: Object.freeze(['create', 'import']),
  recovery_corrupt: Object.freeze([]),
});

const SAFE_ERROR = 'invalid_warehouse_setup_response';
const VALIDATION_ERROR = 'invalid_warehouse_setup_request';
const CREATE_FIELDS = Object.freeze([
  'client_warehouse_id', 'name', 'latitude', 'longitude', 'comment',
  'city', 'country', 'region', 'street', 'house', 'building', 'apartment', 'floor',
  'entrance', 'door_code', 'postal_code', 'geo_id',
  'first_name', 'last_name', 'patronymic', 'phone', 'email',
]);
const IMPORT_FIELDS = Object.freeze(['station_id']);
const ADDRESS_FIELDS = Object.freeze([
  'city', 'country', 'region', 'street', 'house', 'building', 'apartment', 'floor',
  'entrance', 'door_code', 'postal_code',
]);
const CONTACT_FIELDS = Object.freeze(['first_name', 'last_name', 'patronymic', 'phone', 'email']);
const FIELD_PRESENTATION = Object.freeze({
  client_warehouse_id: () => Object.freeze({ label: __('Store pickup location ID', 'yandex-delivery-for-woocommerce'), placeholder: 'main-location', required: true }),
  name: () => Object.freeze({ label: __('Pickup location name', 'yandex-delivery-for-woocommerce'), placeholder: __('Main pickup location', 'yandex-delivery-for-woocommerce'), required: true }),
  latitude: () => Object.freeze({ label: __('Latitude', 'yandex-delivery-for-woocommerce'), placeholder: '55.7558', required: true, type: 'number', step: 'any' }),
  longitude: () => Object.freeze({ label: __('Longitude', 'yandex-delivery-for-woocommerce'), placeholder: '37.6176', required: true, type: 'number', step: 'any' }),
  comment: () => Object.freeze({ label: __('Delivery instructions', 'yandex-delivery-for-woocommerce'), placeholder: __('Optional', 'yandex-delivery-for-woocommerce') }),
  city: () => Object.freeze({ label: __('City', 'yandex-delivery-for-woocommerce'), placeholder: __('Moscow', 'yandex-delivery-for-woocommerce') }),
  country: () => Object.freeze({ label: __('Country code', 'yandex-delivery-for-woocommerce'), placeholder: 'RU' }),
  region: () => Object.freeze({ label: __('Region', 'yandex-delivery-for-woocommerce'), placeholder: __('Optional', 'yandex-delivery-for-woocommerce') }),
  street: () => Object.freeze({ label: __('Street', 'yandex-delivery-for-woocommerce'), placeholder: __('Tverskaya', 'yandex-delivery-for-woocommerce') }),
  house: () => Object.freeze({ label: __('House', 'yandex-delivery-for-woocommerce'), placeholder: '1' }),
  building: () => Object.freeze({ label: __('Building', 'yandex-delivery-for-woocommerce'), placeholder: __('Optional', 'yandex-delivery-for-woocommerce') }),
  apartment: () => Object.freeze({ label: __('Apartment / office', 'yandex-delivery-for-woocommerce'), placeholder: __('Optional', 'yandex-delivery-for-woocommerce') }),
  floor: () => Object.freeze({ label: __('Floor', 'yandex-delivery-for-woocommerce'), placeholder: __('Optional', 'yandex-delivery-for-woocommerce') }),
  entrance: () => Object.freeze({ label: __('Entrance', 'yandex-delivery-for-woocommerce'), placeholder: __('Optional', 'yandex-delivery-for-woocommerce') }),
  door_code: () => Object.freeze({ label: __('Door code', 'yandex-delivery-for-woocommerce'), placeholder: __('Optional', 'yandex-delivery-for-woocommerce') }),
  postal_code: () => Object.freeze({ label: __('Postal code', 'yandex-delivery-for-woocommerce'), placeholder: __('Optional', 'yandex-delivery-for-woocommerce') }),
  geo_id: () => Object.freeze({ label: __('Yandex Geo ID', 'yandex-delivery-for-woocommerce'), placeholder: '213', required: true, type: 'number', step: '1' }),
  first_name: () => Object.freeze({ label: __('Contact first name', 'yandex-delivery-for-woocommerce'), placeholder: __('Ivan', 'yandex-delivery-for-woocommerce') }),
  last_name: () => Object.freeze({ label: __('Contact last name', 'yandex-delivery-for-woocommerce'), placeholder: __('Ivanov', 'yandex-delivery-for-woocommerce') }),
  patronymic: () => Object.freeze({ label: __('Contact patronymic', 'yandex-delivery-for-woocommerce'), placeholder: __('Optional', 'yandex-delivery-for-woocommerce') }),
  phone: () => Object.freeze({ label: __('Contact phone', 'yandex-delivery-for-woocommerce'), placeholder: '+7 900 000-00-00', type: 'tel' }),
  email: () => Object.freeze({ label: __('Contact email', 'yandex-delivery-for-woocommerce'), placeholder: 'shop@example.com', type: 'email' }),
  station_id: () => Object.freeze({ label: __('Yandex station ID', 'yandex-delivery-for-woocommerce'), placeholder: 'station-id', required: true }),
});
const ACTION_LABELS = Object.freeze({
  create: () => __('Create pickup location', 'yandex-delivery-for-woocommerce'),
  import: () => __('Import pickup location', 'yandex-delivery-for-woocommerce'),
  reconcile: () => __('Check provider result', 'yandex-delivery-for-woocommerce'),
  retry: () => __('Retry pickup location creation', 'yandex-delivery-for-woocommerce'),
});
const PHASE_MESSAGES = Object.freeze({
  idle: () => __('Import an existing Yandex Delivery pickup location or create a new one.', 'yandex-delivery-for-woocommerce'),
  error: () => __('Pickup location setup failed. Check the details and try again.', 'yandex-delivery-for-woocommerce'),
  pending: () => __('Pickup location setup is in progress.', 'yandex-delivery-for-woocommerce'),
  unknown: () => __('The provider result is uncertain. Check the provider before retrying.', 'yandex-delivery-for-woocommerce'),
  retry_ready: () => __('The previous creation was not found at the provider. You can retry it safely.', 'yandex-delivery-for-woocommerce'),
  configured: () => __('The merchant pickup location is configured.', 'yandex-delivery-for-woocommerce'),
  recovery_corrupt: () => __('Pickup location setup needs repair before it can continue.', 'yandex-delivery-for-woocommerce'),
});

const hasOwn = (value, key) => Object.prototype.hasOwnProperty.call(value, key);

const normalizeState = (value) => {
  if (!value || typeof value !== 'object' || value.schemaVersion !== SCHEMA_VERSION || !hasOwn(PHASE_ACTIONS, value.phase)) {
    return { schemaVersion: SCHEMA_VERSION, phase: 'recovery_corrupt', mode: null, allowedActions: [], errorCode: SAFE_ERROR };
  }

  const allowed = Array.isArray(value.allowedActions) ? value.allowedActions : [];
  const permitted = PHASE_ACTIONS[value.phase];
  const state = {
    schemaVersion: SCHEMA_VERSION,
    phase: value.phase,
    mode: value.mode === 'create' || value.mode === 'import' ? value.mode : null,
    allowedActions: permitted.filter((action) => allowed.includes(action)),
    hasError: typeof value.errorCode === 'string' && value.errorCode !== '',
    // Server error codes are not needed to collect a request. Deliberately do
    // not retain an arbitrary response string at this rendering boundary.
    errorCode: null,
  };

  if (value.phase === 'configured' && typeof value.configuredStationId === 'string' && value.configuredStationId.trim() !== '') {
    state.configuredStationId = value.configuredStationId;
  }

  return state;
};

const append = (parent, child) => {
  parent.appendChild(child);
  return child;
};

const field = (form, fields, name, action, overrides = {}) => {
  const presentation = {
    ...(FIELD_PRESENTATION[name]?.() || { label: __('Pickup location field', 'yandex-delivery-for-woocommerce'), placeholder: '' }),
    ...overrides,
  };
  const id = `ydwc-warehouse-${action}-${name}`;
  const label = document.createElement('label');
  label.htmlFor = id;
  label.textContent = presentation.label;
  label.dataset.warehouseLabel = name;
  const input = document.createElement('input');
  input.id = id;
  input.type = presentation.type || 'text';
  input.name = name;
  input.dataset.warehouseField = name;
  input.value = '';
  input.placeholder = presentation.placeholder || '';
  input.required = presentation.required === true;
  if (presentation.step) input.step = presentation.step;
  fields[name] = input;
  append(form, label);
  append(form, input);
};

const formIntroduction = (form, title, description) => {
  const heading = document.createElement('h3');
  heading.textContent = title;
  append(form, heading);
  const copy = document.createElement('p');
  copy.textContent = description;
  append(form, copy);
};

const formSection = (form, title) => {
  const heading = document.createElement('h4');
  heading.textContent = title;
  append(form, heading);
};

const formHasOnly = (form, names) => {
  if (!form.elements || typeof form.elements.length !== 'number') return true;
  const supplied = Array.from(form.elements)
    .map((element) => element && element.name)
    .filter((name) => typeof name === 'string' && name !== '');
  return supplied.length === names.length
    && supplied.every((name) => names.includes(name))
    && new Set(supplied).size === names.length;
};

const stringValue = (fields, name) => {
  const value = fields[name] && fields[name].value;
  return typeof value === 'string' ? value : null;
};

const nonBlankString = (fields, name) => {
  const value = stringValue(fields, name);
  return value !== null && value.trim() !== '' ? value : null;
};

const finiteCoordinate = (fields, name, minimum, maximum) => {
  const value = stringValue(fields, name);
  if (value === null || value.trim() === '') return null;
  const number = Number(value);
  return Number.isFinite(number) && number >= minimum && number <= maximum ? number : null;
};

const positiveInteger = (fields, name) => {
  const value = stringValue(fields, name);
  if (value === null || value.trim() === '') return null;
  const number = Number(value);
  return Number.isInteger(number) && number > 0 ? number : null;
};

const createRequest = (form, fields) => {
  if (!formHasOnly(form, CREATE_FIELDS)) return null;
  const clientWarehouseId = nonBlankString(fields, 'client_warehouse_id');
  const name = nonBlankString(fields, 'name');
  const latitude = finiteCoordinate(fields, 'latitude', -90, 90);
  const longitude = finiteCoordinate(fields, 'longitude', -180, 180);
  const geoId = positiveInteger(fields, 'geo_id');
  const comment = stringValue(fields, 'comment');
  if (clientWarehouseId === null || name === null || latitude === null || longitude === null || geoId === null || comment === null) return null;

  const address = {};
  for (const name of ADDRESS_FIELDS) {
    const value = stringValue(fields, name);
    if (value === null) return null;
    address[name] = value;
  }
  address.geo_id = geoId;

  const contact = {};
  for (const name of CONTACT_FIELDS) {
    const value = stringValue(fields, name);
    if (value === null) return null;
    contact[name] = value;
  }

  return {
    client_warehouse_id: clientWarehouseId,
    name,
    location: {
      coordinates: { latitude, longitude },
      comment,
      address,
    },
    contact,
  };
};

const importRequest = (form, fields) => {
  if (!formHasOnly(form, IMPORT_FIELDS)) return null;
  const stationId = nonBlankString(fields, 'station_id');
  if (stationId === null) return null;
  return { station_id: stationId };
};

const actionButton = (form, action, submit) => {
  const button = document.createElement('button');
  button.type = submit ? 'submit' : 'button';
  button.className = 'button button-primary';
  button.dataset.warehouseAction = action;
  button.textContent = ACTION_LABELS[action]?.() || __('Continue', 'yandex-delivery-for-woocommerce');
  append(form, button);
  return button;
};

const createForm = (action, run) => {
  const form = document.createElement('form');
  const fields = Object.create(null);
  form.dataset.warehouseForm = action;
  formIntroduction(
    form,
    action === 'retry'
      ? __('Retry pickup location creation', 'yandex-delivery-for-woocommerce')
      : __('Create a new pickup location', 'yandex-delivery-for-woocommerce'),
    __('Use the pickup address to create a pickup location for the account linked to the Delivery token.', 'yandex-delivery-for-woocommerce'),
  );
  formSection(form, __('Pickup location', 'yandex-delivery-for-woocommerce'));
  ['client_warehouse_id', 'name', 'latitude', 'longitude', 'comment'].forEach((name) => field(form, fields, name, action));
  formSection(form, __('Address', 'yandex-delivery-for-woocommerce'));
  ADDRESS_FIELDS.forEach((name) => field(form, fields, name, action));
  field(form, fields, 'geo_id', action);
  formSection(form, __('Contact', 'yandex-delivery-for-woocommerce'));
  CONTACT_FIELDS.forEach((name) => field(form, fields, name, action));
  const submit = () => run(action, () => createRequest(form, fields));
  form.addEventListener('submit', (event) => { event.preventDefault(); submit(); });
  const button = actionButton(form, action, true);
  button.addEventListener('click', (event) => { event.preventDefault(); submit(); });
  return form;
};

const importForm = (run) => {
  const form = document.createElement('form');
  const fields = Object.create(null);
  form.dataset.warehouseForm = 'import';
  formIntroduction(
    form,
    __('Import an existing pickup location', 'yandex-delivery-for-woocommerce'),
    __('Enter the station ID from the Yandex Delivery account.', 'yandex-delivery-for-woocommerce'),
  );
  field(form, fields, 'station_id', 'import');
  const submit = () => run('import', () => importRequest(form, fields));
  form.addEventListener('submit', (event) => { event.preventDefault(); submit(); });
  const button = actionButton(form, 'import', true);
  button.addEventListener('click', (event) => { event.preventDefault(); submit(); });
  return form;
};

const plainAction = (action, run) => {
  const button = document.createElement('button');
  button.type = 'button';
  button.className = 'button button-primary';
  button.dataset.warehouseAction = action;
  button.textContent = ACTION_LABELS[action]?.() || __('Continue', 'yandex-delivery-for-woocommerce');
  button.addEventListener('click', () => run(action, () => ({})));
  return button;
};

const render = (root, state, run, localError) => {
  root.replaceChildren();
  root.dataset.phase = state.phase;
  if (localError || state.hasError) root.dataset.errorCode = localError || 'warehouse_setup_failed';
  else delete root.dataset.errorCode;

  const heading = document.createElement('h2');
  heading.textContent = __('Merchant pickup location', 'yandex-delivery-for-woocommerce');
  append(root, heading);
  const feedback = document.createElement('p');
  feedback.dataset.warehouseFeedback = '';
  feedback.textContent = localError
    ? __('Check the required pickup location fields and their formats.', 'yandex-delivery-for-woocommerce')
    : (PHASE_MESSAGES[state.phase] || PHASE_MESSAGES.recovery_corrupt)();
  append(root, feedback);
  root.__ydwcWarehouseFeedback = feedback;

  const forms = new Map();
  const choices = new Map();
  const switchable = state.allowedActions.includes('create') && state.allowedActions.includes('import');
  if (switchable) {
    const modes = append(root, document.createElement('div'));
    modes.className = 'ydwc-warehouse-setup-modes';
    ['import', 'create'].forEach((mode) => {
      const button = append(modes, document.createElement('button'));
      button.type = 'button';
      button.className = 'button button-secondary';
      button.dataset.warehouseMode = mode;
      button.textContent = ACTION_LABELS[mode]();
      button.ariaPressed = String(mode === 'import');
      button.addEventListener('click', () => {
        forms.forEach((form, action) => { form.hidden = action !== mode; });
        choices.forEach((choice, action) => { choice.ariaPressed = String(action === mode); });
      });
      choices.set(mode, button);
    });
  }
  state.allowedActions.forEach((action) => {
    let form;
    if (action === 'create' || action === 'retry') form = createForm(action, run);
    else if (action === 'import') form = importForm(run);
    else { append(root, plainAction(action, run)); return; }
    form.hidden = switchable && action === 'create';
    forms.set(action, form);
    append(root, form);
  });

  if (state.configuredStationId) {
    const station = document.createElement('p');
    station.dataset.configuredStationId = state.configuredStationId;
    // translators: %s is the warehouse station identifier from Yandex Delivery.
    station.textContent = sprintf(__('Station ID: %s', 'yandex-delivery-for-woocommerce'), state.configuredStationId);
    append(root, station);
  }
};

/**
 * Mounts the server-driven warehouse setup component. Actions are injected so
 * this module remains free of routes, nonces, and policy decisions.
 */
export const mountWarehouseSetup = ({ root, initialState, actions }) => {
  if (!root || typeof root !== 'object' || !actions || typeof actions !== 'object') {
    throw new TypeError('A root and action map are required.');
  }

  const mounted = root.__ydwcWarehouseSetup;
  if (mounted) {
    mounted.update(initialState);
    return mounted.api;
  }

  let state = normalizeState(initialState);
  let inFlight = false;
  let active = true;
  let revision = 0;
  let localError = null;
  const update = (next) => {
    revision += 1;
    state = normalizeState(next);
    localError = null;
    if (active) render(root, state, run, localError);
  };
  const failClosed = () => update({ schemaVersion: SCHEMA_VERSION, phase: 'recovery_corrupt', allowedActions: [], errorCode: SAFE_ERROR });
  const validationFailed = () => {
    localError = VALIDATION_ERROR;
    if (active) {
      root.dataset.errorCode = localError;
      if (root.__ydwcWarehouseFeedback) {
        root.__ydwcWarehouseFeedback.textContent = __('Check the required pickup location fields and their formats.', 'yandex-delivery-for-woocommerce');
      }
    }
  };
  const run = async (action, buildRequest) => {
    if (!active || inFlight || !state.allowedActions.includes(action) || typeof actions[action] !== 'function') return;
    let request;
    try {
      request = buildRequest();
    } catch (_) {
      validationFailed();
      return;
    }
    if (!request || typeof request !== 'object') {
      validationFailed();
      return;
    }

    inFlight = true;
    localError = null;
    const requestRevision = revision;
    render(root, { ...state, allowedActions: [] }, run, localError);
    try {
      const response = await actions[action](request);
      if (!active) return;
      if (requestRevision !== revision || !response || response.schemaVersion !== SCHEMA_VERSION) {
        failClosed();
        return;
      }
      update(response);
    } catch (_) {
      if (active) failClosed();
    } finally {
      inFlight = false;
    }
  };
  const api = Object.freeze({
    update,
    unmount: () => {
      if (!active) return;
      active = false;
      root.replaceChildren();
      delete root.__ydwcWarehouseSetup;
    },
  });

  root.__ydwcWarehouseSetup = { api, update };
  render(root, state, run, localError);
  return api;
};
