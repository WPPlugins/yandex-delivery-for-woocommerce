import { _nx, sprintf } from '../../i18n.js';

const element = (documentRef, tag, { className = '', text = '', attributes = {} } = {}) => {
  const node = documentRef.createElement(tag);
  if (className) node.className = className;
  if (text) node.textContent = text;
  Object.entries(attributes).forEach(([name, value]) => node.setAttribute(name, value));
  return node;
};

const shipmentDetails = (documentRef, group) => {
  if (group.leg_count < 2) return null;
  const details = element(documentRef, 'details', { className: 'ydwc-checkout-group__shipments' });
  details.append(element(documentRef, 'summary', {
    text: sprintf(
      _nx(
        '%d shipment',
        '%d shipments',
        group.leg_count,
        'checkout delivery legs',
        'yandex-delivery-for-woocommerce',
      ),
      group.leg_count,
    ),
  }));
  const list = element(documentRef, 'ul');
  group.shipments.forEach((shipment) => {
    const item = element(documentRef, 'li');
    item.append(element(documentRef, 'strong', { text: shipment.label }));
    if (shipment.products) item.append(element(documentRef, 'span', { text: shipment.products }));
    list.append(item);
  });
  details.append(list);
  return details;
};

/** Renders only inside the plugin-owned Classic fragment root. */
export const renderClassicCheckoutGroup = (root, group) => {
  if (!root || !root.ownerDocument) throw new TypeError('A Classic checkout group root is required.');
  const details = shipmentDetails(root.ownerDocument, group);
  root.replaceChildren(...(details ? [details] : []));
  root.dataset.ydwcGroupFingerprint = group.fingerprint;
  root.dataset.ydwcGroupRendered = group.fingerprint;
};
