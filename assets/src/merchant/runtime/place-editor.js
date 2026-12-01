import { bindPackingControls } from './packing-controls.js';

const EDITOR_SELECTOR = '[data-ydwc-place-editor]';
const PLACE_SELECTOR = '[data-ydwc-place]';
const ALLOCATION_SELECTOR = '[data-ydwc-allocation]';
const CONTROL_SELECTOR = [
  '[data-ydwc-add-place]',
  '[data-ydwc-remove-place]',
  '[data-ydwc-add-allocation]',
  '[data-ydwc-remove-allocation]',
].join(',');

const bindings = new WeakMap();

const editorFrom = (root) => {
  if (!root || typeof root.querySelector !== 'function') {
    throw new TypeError('Shipment place editor is invalid.');
  }
  const editor = root.matches?.(EDITOR_SELECTOR) ? root : root.querySelector(EDITOR_SELECTOR);
  if (!editor) throw new TypeError('Shipment place editor is unavailable.');
  return editor;
};

const requiredElement = (root, selector, message) => {
  const matches = root.querySelectorAll(selector);
  if (matches.length !== 1) throw new TypeError(message);
  return matches[0];
};

const placeField = (root, name, message) => {
  const field = requiredElement(root, `[data-ydwc-place-field="${name}"]`, message);
  if (!('value' in field)) throw new TypeError(message);
  return field;
};

const allocationField = (root, name, message) => {
  const field = requiredElement(root, `[data-ydwc-allocation-field="${name}"]`, message);
  if (!('value' in field)) throw new TypeError(message);
  return field;
};

const invalidField = (field, message) => {
  field.setAttribute('aria-invalid', 'true');
  const allocation = field.closest(ALLOCATION_SELECTOR);
  const fallback = allocation?.querySelector(
    '[data-ydwc-allocation-field]:not([type="hidden"]):not([disabled])',
  );
  const focusTarget = field.matches('input[type="hidden"]') ? fallback : field;
  focusTarget?.focus();
  throw new TypeError(message);
};

const integerField = (field, minimum, message) => {
  const normalized = String(field.value).trim();
  if (!/^\d+$/.test(normalized)) invalidField(field, message);
  const parsed = Number(normalized);
  if (!Number.isSafeInteger(parsed) || parsed < minimum) invalidField(field, message);
  field.removeAttribute('aria-invalid');
  return parsed;
};

const parcelInteger = (place, name) => integerField(
  placeField(place, name, 'Shipment place parcel field is unavailable.'),
  1,
  'Shipment place parcel values must be positive integers.',
);

const cloneEntry = (template, selector, message) => {
  if (!template || template.tagName !== 'TEMPLATE' || !template.content) throw new TypeError(message);
  const fragment = template.content.cloneNode(true);
  if (fragment.querySelectorAll(selector).length !== 1) throw new TypeError(message);
  return fragment;
};

const nativeButton = (button) => {
  if (!button || button.tagName !== 'BUTTON') {
    throw new TypeError('Shipment place editor actions must use native buttons.');
  }
  button.type = 'button';
  return button;
};

const placesIn = (editor) => [...requiredElement(
  editor,
  '[data-ydwc-place-list]',
  'Shipment place list is unavailable.',
).querySelectorAll(PLACE_SELECTOR)];

const allocationsIn = (place) => [...requiredElement(
  place,
  '[data-ydwc-allocation-list]',
  'Shipment place allocation list is unavailable.',
).querySelectorAll(ALLOCATION_SELECTOR)];

const placeHeading = (place) => place.querySelector('[data-ydwc-place-heading], legend, h2, h3, h4');

const syncPlaceHeadings = (editor, places) => {
  const base = String(editor.dataset.ydwcPackageLabel || '').trim();
  if (base === '') throw new TypeError('Shipment place package label is unavailable.');
  places.forEach((place, index) => {
    const heading = placeHeading(place);
    if (!heading) return;
    heading.textContent = `${base} ${index + 1}`;
  });
};

const syncRemoveControls = (editor) => {
  editor.querySelectorAll(CONTROL_SELECTOR).forEach(nativeButton);
  const places = placesIn(editor);
  syncPlaceHeadings(editor, places);
  places.forEach((place) => {
    const removePlace = requiredElement(
      place,
      '[data-ydwc-remove-place]',
      'Shipment place remove action is unavailable.',
    );
    nativeButton(removePlace).disabled = places.length <= 1;
    const allocations = allocationsIn(place);
    allocations.forEach((allocation) => {
      const removeAllocation = requiredElement(
        allocation,
        '[data-ydwc-remove-allocation]',
        'Shipment place allocation remove action is unavailable.',
      );
      nativeButton(removeAllocation).disabled = allocations.length <= 1 && !editor.querySelector('[data-ydwc-product]');
    });
  });
};

const appendAllocation = (place) => {
  const list = requiredElement(
    place,
    '[data-ydwc-allocation-list]',
    'Shipment place allocation list is unavailable.',
  );
  const template = requiredElement(
    place,
    'template[data-ydwc-allocation-template]',
    'Shipment place allocation template is invalid.',
  );
  list.append(cloneEntry(template, ALLOCATION_SELECTOR, 'Shipment place allocation template is invalid.'));
  const allocations = allocationsIn(place);
  return allocations[allocations.length - 1];
};

const appendPlace = (editor) => {
  const list = requiredElement(editor, '[data-ydwc-place-list]', 'Shipment place list is unavailable.');
  const template = requiredElement(
    editor,
    'template[data-ydwc-place-template]',
    'Shipment place template is invalid.',
  );
  list.append(cloneEntry(template, PLACE_SELECTOR, 'Shipment place template is invalid.'));
  const places = placesIn(editor);
  const place = places[places.length - 1];
  if (editor.querySelector('[data-ydwc-product]')) {
    allocationsIn(place).forEach((row) => row.remove());
    const barcodes = new Set(places.map((box) => placeField(box, 'barcode').value));
    let index = places.length;
    while (barcodes.has(`BOX-${index}`)) index += 1;
    placeField(place, 'barcode').value = `BOX-${index}`;
  } else if (allocationsIn(place).length === 0) appendAllocation(place);
  return place;
};

const firstEditableField = (root) => root?.querySelector([
  'input:not([type="hidden"]):not([disabled])',
  'select:not([disabled])',
  'textarea:not([disabled])',
].join(','));

const focusFirst = (candidates) => {
  const target = candidates.find((candidate) => candidate && !candidate.disabled);
  target?.focus();
};

export const placePlanPayload = (container) => {
  const editor = editorFrom(container);
  const places = placesIn(editor);
  if (places.length === 0) throw new TypeError('Shipment place plan requires at least one place.');
  const payload = places.map((place) => {
    const barcodeField = placeField(place, 'barcode', 'Shipment place barcode is unavailable.');
    const barcode = String(barcodeField.value).trim();
    if (barcode === '') invalidField(barcodeField, 'Shipment place barcode must not be blank.');
    barcodeField.removeAttribute('aria-invalid');
    const parcel = {
      length_mm: parcelInteger(place, 'length_mm'),
      width_mm: parcelInteger(place, 'width_mm'),
      height_mm: parcelInteger(place, 'height_mm'),
      weight_g: parcelInteger(place, 'weight_g'),
    };
    const allocationNodes = allocationsIn(place);
    if (allocationNodes.length === 0) {
      throw new TypeError('Shipment place requires at least one allocation.');
    }
    const allocations = allocationNodes.map((allocation) => {
      const itemIndex = allocationField(
        allocation,
        'item_index',
        'Shipment place allocation item index is unavailable.',
      );
      if (itemIndex.tagName !== 'SELECT' && !(itemIndex.tagName === 'INPUT' && itemIndex.type === 'hidden')) {
        invalidField(itemIndex, 'Shipment place allocation item index must stay in a hidden input or select.');
      }
      return {
        item_index: integerField(
          itemIndex,
          0,
          'Shipment place allocation item index must be a non-negative integer.',
        ),
        quantity: integerField(
          allocationField(
            allocation,
            'quantity',
            'Shipment place allocation quantity is unavailable.',
          ),
          1,
          'Shipment place allocation quantity must be a positive integer.',
        ),
      };
    });
    return { barcode, parcel, allocations };
  });
  return JSON.stringify(payload);
};

export const bindPlaceEditor = (root) => {
  const editor = editorFrom(root);
  if (bindings.has(editor)) return bindings.get(editor);
  const packing = bindPackingControls(editor, {
    places: () => placesIn(editor), allocations: allocationsIn,
    addPlace: () => appendPlace(editor), addRow: appendAllocation,
    syncHeadings: () => syncRemoveControls(editor),
  });
  const onClick = (event) => {
    const button = typeof event.target?.closest === 'function' ? event.target.closest(CONTROL_SELECTOR) : null;
    if (!button || !editor.contains(button)) return;
    nativeButton(button);
    event.preventDefault();
    let focusAfterSync = null;
    if (button.matches('[data-ydwc-add-place]')) {
      const place = appendPlace(editor);
      focusAfterSync = () => firstEditableField(place)?.focus();
    } else if (button.matches('[data-ydwc-remove-place]')) {
      const places = placesIn(editor);
      const place = button.closest(PLACE_SELECTOR);
      const index = places.indexOf(place);
      const remaining = places[index - 1] || places[index + 1];
      if (places.length > 1) {
        place?.remove();
        focusAfterSync = () => focusFirst([
          remaining?.querySelector('[data-ydwc-remove-place]'),
          firstEditableField(remaining),
          editor.querySelector('[data-ydwc-add-place]'),
        ]);
      }
    } else if (button.matches('[data-ydwc-add-allocation]')) {
      const place = button.closest(PLACE_SELECTOR);
      if (place) {
        const allocation = appendAllocation(place);
        focusAfterSync = () => firstEditableField(allocation)?.focus();
      }
    } else if (button.matches('[data-ydwc-remove-allocation]')) {
      const place = button.closest(PLACE_SELECTOR);
      if (place) {
        const allocations = allocationsIn(place);
        const allocation = button.closest(ALLOCATION_SELECTOR);
        const index = allocations.indexOf(allocation);
        const remaining = allocations[index - 1] || allocations[index + 1];
        if (allocations.length > 1 || packing) {
          allocation?.remove();
          packing?.recalculate(place);
          focusAfterSync = () => focusFirst([
            remaining?.querySelector('[data-ydwc-remove-allocation]'),
            firstEditableField(remaining),
            place.querySelector('[data-ydwc-add-allocation]'),
          ]);
        }
      }
    }
    syncRemoveControls(editor);
    packing?.refresh();
    focusAfterSync?.();
  };
  editor.addEventListener('click', onClick);
  syncRemoveControls(editor);
  const binding = Object.freeze({
    destroy: () => {
      editor.removeEventListener('click', onClick);
      packing?.destroy();
      bindings.delete(editor);
    },
  });
  bindings.set(editor, binding);
  return binding;
};
