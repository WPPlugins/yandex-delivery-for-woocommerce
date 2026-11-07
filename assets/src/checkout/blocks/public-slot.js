import { _nx, sprintf } from '../../i18n.js';

const PLUGIN_NAME = 'yandex-delivery-checkout';
const PLUGIN_SCOPE = 'woocommerce-checkout';
const OWNED_ROOT_SELECTOR = '.ydwc-checkout-mount[data-ydwc-block-root="1"]';
const FINGERPRINT = /^[a-f0-9]{64}$/;
const SEARCH_IDENTITY = /^v1:[a-f0-9]{64}$/;

let registered = false;

const exactKeys = (value, keys) => value && typeof value === 'object' && !Array.isArray(value)
  && Object.keys(value).length === keys.length
  && keys.every((key) => Object.prototype.hasOwnProperty.call(value, key));
const text = (value) => typeof value === 'string' && value.trim() !== '';

const validAggregate = (aggregate, group) => {
  if (aggregate === null) return true;
  const keys = [
    'fingerprint', 'group_fingerprint', 'leg_count', 'adjusted_price_minor_units',
    'estimated_delivery_days', 'price_label', 'eta_label',
  ];
  return exactKeys(aggregate, keys)
    && FINGERPRINT.test(aggregate.fingerprint)
    && aggregate.group_fingerprint === group.fingerprint
    && aggregate.leg_count === group.leg_count
    && Number.isSafeInteger(aggregate.adjusted_price_minor_units)
    && aggregate.adjusted_price_minor_units >= 0
    && (aggregate.estimated_delivery_days === null
      || (Number.isSafeInteger(aggregate.estimated_delivery_days) && aggregate.estimated_delivery_days >= 0))
    && text(aggregate.price_label) && text(aggregate.eta_label);
};

const validPickup = (pickup) => exactKeys(pickup, [
  'package_key', 'shipping_method_instance_id', 'selected_rate_id', 'pickup_search_identity',
  'package_label', 'map_enabled', 'pickup_filters_enabled',
])
  && [pickup.package_key, pickup.shipping_method_instance_id, pickup.selected_rate_id, pickup.package_label].every(text)
  && /^yandex_delivery_pickup:(?:0|[1-9][0-9]*)$/.test(pickup.selected_rate_id)
  && pickup.selected_rate_id === `yandex_delivery_pickup:${pickup.shipping_method_instance_id}`
  && SEARCH_IDENTITY.test(pickup.pickup_search_identity)
  && typeof pickup.map_enabled === 'boolean'
  && typeof pickup.pickup_filters_enabled === 'boolean';

export const validateCheckoutGroup = (group) => {
  const keys = [
    'fingerprint', 'leg_count', 'aggregate', 'pickup', 'shipments',
  ];
  const allowed = Object.prototype.hasOwnProperty.call(group || {}, 'pickup_estimate')
    ? [...keys, 'pickup_estimate'] : keys;
  if (!exactKeys(group, allowed) || !FINGERPRINT.test(group.fingerprint)
    || !Number.isSafeInteger(group.leg_count) || group.leg_count < 1
    || !Array.isArray(group.shipments) || group.shipments.length !== group.leg_count
    || group.shipments.some((shipment) => !exactKeys(shipment, ['label', 'products'])
      || !text(shipment.label) || typeof shipment.products !== 'string')
    || !validAggregate(group.aggregate, group)
    || (group.pickup !== null && !validPickup(group.pickup))
    || (group.pickup_estimate != null && !validPickup(group.pickup_estimate))) {
    throw new TypeError('Invalid checkout delivery group.');
  }
  return Object.freeze({
    ...group,
    shipments: Object.freeze(group.shipments.map((shipment) => Object.freeze({ ...shipment }))),
    aggregate: group.aggregate ? Object.freeze({ ...group.aggregate }) : null,
    pickup: group.pickup ? Object.freeze({ ...group.pickup }) : null,
  });
};

export const blocksCheckoutGroup = (extensions, config) => {
  const extension = extensions?.['yandex-delivery'];
  const candidate = extension && Object.prototype.hasOwnProperty.call(extension, 'group')
    ? extension.group
    : config?.group;
  return candidate === null || candidate === undefined ? null : validateCheckoutGroup(candidate);
};

const ShipmentDetails = ({ group, createElement }) => group.leg_count < 2 ? null : createElement(
  'details',
  { className: 'ydwc-checkout-group__shipments' },
  createElement(
    'summary',
    null,
    sprintf(
      _nx(
        '%d shipment',
        '%d shipments',
        group.leg_count,
        'checkout delivery legs',
        'yandex-delivery-for-woocommerce',
      ),
      group.leg_count,
    ),
  ),
  createElement(
    'ul',
    null,
    ...group.shipments.map((shipment, index) => createElement(
      'li',
      { key: `${index}:${shipment.label}` },
      createElement('strong', null, shipment.label),
      shipment.products === '' ? null : createElement('span', null, shipment.products),
    )),
  ),
);

const OwnedDeliveryGroup = ({ extensions, config, createElement, onRootReady }) => {
  const group = blocksCheckoutGroup(extensions, config);
  if (!group || group.pickup === null) return null;
  const pickup = group.pickup;
  return createElement(
    'section',
    {
      key: group.fingerprint,
      className: 'ydwc-checkout-mount ydwc-checkout-group',
      'data-ydwc-block-root': '1',
      'data-ydwc-group-fingerprint': group.fingerprint,
      'data-ydwc-package-index': '0',
      'data-ydwc-package-key': pickup?.package_key || '',
      'data-ydwc-shipping-method-instance-id': pickup?.shipping_method_instance_id || '',
      'data-ydwc-selected-rate-id': pickup?.selected_rate_id || '',
      'data-ydwc-pickup-search-identity': pickup?.pickup_search_identity || '',
      'data-ydwc-package-label': pickup?.package_label || '',
      'data-ydwc-map-enabled': pickup?.map_enabled === true ? '1' : '0',
      'data-ydwc-pickup-filters-enabled': pickup?.pickup_filters_enabled === false ? '0' : '1',
      ref: (root) => { if (root) onRootReady(root); },
    },
    createElement(ShipmentDetails, { group, createElement }),
  );
};

export const blocksCheckoutMounts = (documentRef, group) => {
  if (!documentRef || typeof documentRef.querySelectorAll !== 'function' || !group) return [];
  const current = validateCheckoutGroup(group);
  return [...documentRef.querySelectorAll(OWNED_ROOT_SELECTOR)].map((root) => (
    root.dataset.ydwcGroupFingerprint === current.fingerprint
      ? { root, checkoutGroup: current, checkoutPackage: current.pickup }
      : null
  )).filter(Boolean);
};

export const registerBlocksCheckoutSlot = ({
  config = globalThis.ydwcCheckout,
  wp = globalThis.wp,
  wc = globalThis.wc,
  onRootReady = () => {},
} = {}) => {
  if (registered) return true;
  if (config?.checkout_surface !== 'blocks') return false;
  const createElement = wp?.element?.createElement;
  const registerPlugin = wp?.plugins?.registerPlugin;
  const ShippingPackagesFill = wc?.blocksCheckout?.ExperimentalOrderShippingPackages;
  if (typeof createElement !== 'function' || typeof registerPlugin !== 'function'
    || typeof ShippingPackagesFill !== 'function' || typeof onRootReady !== 'function') return false;

  try {
    registerPlugin(PLUGIN_NAME, {
      scope: PLUGIN_SCOPE,
      render: () => createElement(
        ShippingPackagesFill,
        null,
        createElement(OwnedDeliveryGroup, { config, createElement, onRootReady }),
      ),
    });
    registered = true;
    return true;
  } catch (_error) {
    return false;
  }
};
