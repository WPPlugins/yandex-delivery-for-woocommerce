const productSelector = '[data-ydwc-product]';
const rowSelector = '[data-ydwc-allocation]';
const placeSelector = '[data-ydwc-place]';
const parcelField = (box, name) => box.querySelector(`[data-ydwc-place-field="${name}"]`);
const itemField = (row) => row.querySelector('[data-ydwc-allocation-field="item_index"]');
const quantityField = (row) => row.querySelector('[data-ydwc-allocation-field="quantity"]');
const measurements = { length_mm: 'length', width_mm: 'width', height_mm: 'height', weight_g: 'weight' };
const positive = (value) => Number.isSafeInteger(value) && value > 0;

export function bindPackingControls(editor, { places, allocations, addPlace, addRow, syncHeadings }) {
  const products = new Map([...editor.querySelectorAll(productSelector)].map((el) => [el.dataset.ydwcProduct, el]));
  if (!products.size) return null;
  const lifetime = new AbortController();
  const listen = (event, callback) => editor.addEventListener(event, callback, { signal: lifetime.signal });
  const dialog = editor.querySelector('dialog');
  const toBox = dialog.querySelector('select');
  const amount = dialog.querySelector('input');
  const submit = editor.querySelector('[data-ydwc-submit]');
  let transfer;
  let drag;

  // Reloaded boxes may contain measured outer dimensions and packaging weight.
  if (editor.querySelector('[data-ydwc-saved="1"]')) {
    places().forEach((box) => Object.keys(measurements).forEach((name) => {
      parcelField(box, name).dataset.measured = '1';
    }));
  }

  function recalculate(box, reset = false) {
    const rows = allocations(box);
    for (const [field, metric] of Object.entries(measurements)) {
      const input = parcelField(box, field);
      if (reset) delete input.dataset.measured;
      if (input.dataset.measured) continue;
      const values = rows.map((row) => {
        const product = products.get(itemField(row).value);
        if (!product) return NaN;
        if (metric !== 'weight') return Number(product.dataset[metric]);
        // Checkout snapshots carry the total weight of the order line.
        return Number(product.dataset.lineWeight) * Number(quantityField(row).value) / Number(product.dataset.quantity);
      });
      const raw = values.reduce((n, value) => metric === 'weight' ? n + value : Math.max(n, value), 0);
      const estimate = Math.ceil(raw);
      input.value = values.every((value) => value > 0) && positive(estimate) ? String(estimate) : '';
    }
  }

  function refresh(editedRow = null) {
    const boxes = places();
    const used = new Map();
    const countRow = (row) => {
      const item = itemField(row).value;
      const count = quantityField(row).valueAsNumber;
      if (positive(count)) used.set(item, (used.get(item) || 0) + count);
    };
    for (const box of boxes) {
      allocations(box).filter((row) => row !== editedRow).forEach(countRow);
    }
    const available = (item) => Number(products.get(item).dataset.quantity) - (used.get(item) || 0);
    if (editedRow) {
      const input = quantityField(editedRow);
      const maximum = available(itemField(editedRow).value);
      if (input.valueAsNumber > maximum) input.value = maximum > 0 ? String(maximum) : '';
      countRow(editedRow);
      recalculate(editedRow.closest(placeSelector));
    }
    const barcodes = new Set();
    let valid = boxes.length > 0;
    for (const box of boxes) {
      const barcode = parcelField(box, 'barcode').value.trim();
      const rows = allocations(box);
      const items = new Set(rows.map((row) => itemField(row).value));
      valid &&= rows.length > 0 && rows.length === items.size && barcode !== '' && !barcodes.has(barcode);
      barcodes.add(barcode);
      for (const input of box.querySelectorAll('[data-ydwc-place-field][type="number"]')) {
        valid &&= positive(Number(input.value)) && input.validity.valid;
      }
      for (const row of rows) {
        const item = itemField(row).value;
        const quantity = Number(quantityField(row).value);
        valid &&= positive(quantity);
        quantityField(row).max = String(available(item) + (positive(quantity) ? quantity : 0));
        for (const option of itemField(row).options) {
          option.disabled = option.value !== item && (items.has(option.value) || available(option.value) <= 0);
        }
        row.draggable = positive(quantity);
        row.querySelector('[data-ydwc-grip]').draggable = row.draggable;
        row.querySelector('[data-ydwc-move]').disabled = boxes.length < 2 || !positive(quantity);
      }
    }
    let assigned = 0;
    let total = 0;
    for (const [item, product] of products) {
      const count = Number(product.dataset.quantity);
      const allocated = used.get(item) || 0;
      const remaining = available(item);
      valid &&= remaining === 0;
      product.querySelector('[data-ydwc-remaining]').textContent = String(remaining);
      product.querySelector('[data-ydwc-pack]').disabled = remaining <= 0;
      product.draggable = remaining > 0;
      assigned += allocated;
      total += count;
    }
    editor.querySelector('[data-ydwc-progress]').textContent = `${assigned} / ${total}`;
    submit.disabled = !valid;
  }

  function put(box, item, count) {
    const existing = allocations(box).find((row) => itemField(row).value === item);
    const row = existing || addRow(box);
    itemField(row).value = item;
    const quantity = quantityField(row);
    quantity.value = String((existing ? Number(quantity.value) : 0) + count);
  }

  function move(source, box, count) {
    if (source.row) {
      const origin = source.row.closest(placeSelector);
      const quantity = quantityField(source.row);
      quantity.value = String(Number(quantity.value) - count);
      if (Number(quantity.value) === 0) source.row.remove();
      recalculate(origin);
    }
    put(box, source.item, count);
    recalculate(box);
    syncHeadings();
    refresh();
  }

  function sourceFrom(target) {
    const row = target.closest(rowSelector);
    if (row) return { row, item: itemField(row).value, count: Number(quantityField(row).value) };
    const product = target.closest(productSelector);
    if (!product) return null;
    return { item: product.dataset.ydwcProduct, count: Number(product.querySelector('[data-ydwc-remaining]').textContent) };
  }

  function choose(source, destination) {
    if (!source || !positive(source.count)) return;
    const origin = source.row?.closest(placeSelector);
    if (destination && destination === origin) return;
    if (destination && source.count === 1) {
      move(source, destination, 1);
      return;
    }
    transfer = source;
    const options = places().flatMap((box, index) => box === origin ? [] : [
      new Option(box.querySelector('legend').textContent, String(index), false, box === destination),
    ]);
    if (!options.length) return;
    toBox.replaceChildren(...options);
    amount.value = String(source.count);
    amount.max = String(source.count);
    dialog.querySelector('[data-ydwc-picker-name]').textContent = products.get(source.item).querySelector('strong').textContent;
    dialog.showModal();
    amount.focus();
    amount.select();
  }

  function apply() {
    if (!dialog.open || !amount.reportValidity()) return;
    const box = places()[Number(toBox.value)];
    if (box && transfer) move(transfer, box, Number(amount.value));
    dialog.close();
    box?.querySelector('[data-ydwc-move]')?.focus();
  }

  function repack(together) {
    const boxes = places();
    const required = together ? 1 : products.size;
    while (boxes.length < required) boxes.push(addPlace());
    boxes.splice(required).forEach((box) => box.remove());
    boxes.forEach((box) => allocations(box).forEach((row) => row.remove()));
    let index = 0;
    for (const [item, product] of products) {
      put(boxes[together ? 0 : index], item, Number(product.dataset.quantity));
      index += 1;
    }
    boxes.forEach((box) => recalculate(box));
    syncHeadings();
    refresh();
  }

  listen('click', (event) => {
    const button = event.target.closest('button');
    if (!button) return;
    if (button.matches('[data-ydwc-pack], [data-ydwc-move]')) choose(sourceFrom(button));
    if (button.matches('[data-ydwc-apply]')) apply();
    if (button.matches('[data-ydwc-dismiss]')) dialog.close();
    if (button.matches('[data-ydwc-combine], [data-ydwc-separate]')) repack(button.hasAttribute('data-ydwc-combine'));
    if (button.matches('[data-ydwc-recalculate]')) {
      recalculate(button.closest(placeSelector), true);
      refresh();
    }
  });
  listen('keydown', (event) => {
    if (dialog.open && event.key === 'Enter' && event.target === amount) {
      event.preventDefault();
      apply();
    }
  });
  listen('input', ({ target }) => {
    if (target === amount && amount.valueAsNumber > Number(amount.max)) amount.value = amount.max;
    const box = target.closest(placeSelector);
    if (!box) return;
    if (target.dataset.ydwcPlaceField) target.dataset.measured = '1';
    refresh(target.closest(rowSelector));
  });
  listen('dragstart', (event) => {
    drag = sourceFrom(event.target);
    if (drag && positive(drag.count)) {
      event.dataTransfer.setData('text/plain', drag.item);
      event.dataTransfer.effectAllowed = 'move';
    }
  });
  listen('dragover', (event) => {
    const box = event.target.closest(placeSelector);
    if (drag && box && drag.row?.closest(placeSelector) !== box) {
      event.preventDefault();
      box.classList.add('ydwc-packing-target');
    }
  });
  listen('dragleave', (event) => {
    const box = event.target.closest(placeSelector);
    if (box && !box.contains(event.relatedTarget)) box.classList.remove('ydwc-packing-target');
  });
  listen('drop', (event) => {
    const box = event.target.closest(placeSelector);
    if (!drag || !box) return;
    event.preventDefault();
    box.classList.remove('ydwc-packing-target');
    choose(drag, box);
    drag = null;
  });
  listen('dragend', () => {
    drag = null;
    places().forEach((box) => box.classList.remove('ydwc-packing-target'));
  });
  refresh();
  return { refresh, recalculate, destroy: () => lifetime.abort() };
}
